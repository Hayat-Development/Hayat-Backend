<?php

namespace App\Http\Controllers\Api\V1;

use App\AppointmentService;
use App\Http\Controllers\Controller;
use App\Models\VoluntaryRequest;
use App\Services\BloodRequestCoordination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BankVoluntaryRequestController extends Controller
{
    public function __construct(
        private readonly AppointmentService $appointments
    ) {}

    public function index(Request $request): JsonResponse
    {
        $bankId = $this->resolveBankId($request);

        $request->validate(['q' => 'nullable|string|max:120', 'kind' => 'sometimes|in:donation,blood_type_check',
            'status' => 'sometimes|in:pending,accepted,declined,cancelled,completed',
            'sort' => 'sometimes|in:latest,oldest', 'page' => 'sometimes|integer|min:1']);
        $query = VoluntaryRequest::query()
            ->with(['donor.donorProfile', 'latestAppointment'])
            ->where('bank_id', $bankId);

        if ($request->filled('kind')) {
            $query->where('kind', $request->string('kind'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('q')) {
            $term = trim((string) $request->input('q'));
            $query->whereHas('donor', function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%");
            });
        }

        $sort = $request->input('sort', 'latest');
        match ($sort) {
            'oldest' => $query->orderBy('id'),
            default => $query->latest('id'),
        };

        return response()->json(VoluntaryRequest::page($query->paginate(15), true));
    }

    public function show(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $bankId = $this->resolveBankId($request);

        if ($voluntaryRequest->bank_id !== $bankId) {
            abort(404);
        }

        $voluntaryRequest->loadMissing(['donor.donorProfile', 'latestAppointment']);
        $reference = $voluntaryRequest->bloodTypeResults()->latest('id')->value('reference');

        return response()->json([
            'data' => $voluntaryRequest->details(true) + ['lab_reference' => $reference],
        ]);
    }

    public function proposeAppointment(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        return response()->json(['data' => $this->appointments->voluntary($request, $voluntaryRequest, false)]);
    }

    public function decline(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $bankId = $this->resolveBankId($request);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:400'],
        ]);

        return DB::transaction(function () use ($request, $voluntaryRequest, $bankId, $data) {
            abort_unless($voluntaryRequest->bank_id === $bankId && $voluntaryRequest->donor_id, 404);
            $donor = $this->appointments->donor($voluntaryRequest->donor_id, false);
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($voluntaryRequest->id);

            if ($locked->bank_id !== $bankId) {
                abort(404);
            }

            $locked->checkVersion((int) $data['expected_version']);

            if ($locked->status !== 'pending') {
                throw new ConflictHttpException('REQUEST_CLOSED: لا يمكن رفض طلب منتهٍ.');
            }

            $locked->update([
                'status' => VoluntaryRequest::STATUS_DECLINED,
                'decision_reason' => $data['reason'],
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'version' => $locked->version + 1,
            ]);

            $this->appointments->event($locked, $request->user(), 'اعتذرت المؤسسة عن الطلب');
            app(BloodRequestCoordination::class)->refreshDonor($donor);

            return response()->json(['data' => $locked->details(true)]);
        });
    }

    private function resolveBankId(Request $request): int
    {
        $user = $request->user();
        $bankId = $user->bank_id ?? $user->blood_bank_id ?? null;

        if (! $bankId) {
            abort(403, 'الحساب غير مرتبط بمؤسسة.');
        }

        return (int) $bankId;
    }
}

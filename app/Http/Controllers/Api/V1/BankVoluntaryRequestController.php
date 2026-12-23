<?php

namespace App\Http\Controllers\Api\V1;

use App\AppointmentService;
use App\Http\Controllers\Controller;
use App\Models\VoluntaryRequest;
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
                    ->orWhere('email', 'like', "%{$term}%");
            });
        }

        $sort = $request->input('sort', 'latest');
        match ($sort) {
            'oldest' => $query->orderBy('id'),
            default => $query->latest('id'),
        };

        return response()->json($query->paginate(15));
    }

    public function show(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $bankId = $this->resolveBankId($request);

        if ($voluntaryRequest->bank_id !== $bankId) {
            abort(404);
        }

        $voluntaryRequest->loadMissing(['donor.donorProfile', 'latestAppointment']);

        return response()->json([
            'data' => $voluntaryRequest,
        ]);
    }

    public function proposeAppointment(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $bankId = $this->resolveBankId($request);
        if ($voluntaryRequest->bank_id !== $bankId) {
            abort(404);
        }

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'scheduled_at' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:400'],
        ]);

        $result = $this->appointments->proposeForVoluntary(
            request: $voluntaryRequest,
            actor: $request->user(),
            scheduledAtIso: $data['scheduled_at'],
            expectedVersion: (int) $data['expected_version'],
            note: $data['note'] ?? null
        );

        return response()->json([
            'data' => [
                'request' => $result['request']->load('donor'),
                'appointment' => $result['appointment'],
            ],
        ]);
    }

    public function decline(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $bankId = $this->resolveBankId($request);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:400'],
        ]);

        return DB::transaction(function () use ($request, $voluntaryRequest, $bankId, $data) {
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($voluntaryRequest->id);

            if ($locked->bank_id !== $bankId) {
                abort(404);
            }

            if ($locked->version !== (int) $data['expected_version']) {
                throw new ConflictHttpException('STALE_VOLUNTARY_REQUEST: تم تحديث الطلب من جلسة أخرى.');
            }

            if (! $locked->isActive()) {
                throw new ConflictHttpException('REQUEST_CLOSED: لا يمكن رفض طلب منتهٍ.');
            }

            $locked->update([
                'status' => VoluntaryRequest::STATUS_DECLINED,
                'decision_reason' => $data['reason'],
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'version' => $locked->version + 1,
            ]);

            $this->appointments->cancelForVoluntary($locked->id);

            return response()->json([
                'data' => $locked->fresh(['donor', 'latestAppointment']),
            ]);
        });
    }

    public function complete(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $bankId = $this->resolveBankId($request);

        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
        ]);

        return DB::transaction(function () use ($voluntaryRequest, $bankId, $data) {
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($voluntaryRequest->id);

            if ($locked->bank_id !== $bankId) {
                abort(404);
            }

            if ($locked->version !== (int) $data['expected_version']) {
                throw new ConflictHttpException('STALE_VOLUNTARY_REQUEST: تم تحديث الطلب من جلسة أخرى.');
            }

            if ($locked->kind !== VoluntaryRequest::KIND_BLOOD_TYPE_CHECK) {
                throw new ConflictHttpException('INVALID_KIND: إكمال الطلب هنا مخصص لفحص الفصيلة فقط.');
            }

            if ($locked->status !== VoluntaryRequest::STATUS_ACCEPTED) {
                throw new ConflictHttpException('INVALID_STATE: يجب أن يكون الطلب مقبولاً لإكماله.');
            }

            $locked->update([
                'status' => VoluntaryRequest::STATUS_COMPLETED,
                'completed_at' => now(),
                'version' => $locked->version + 1,
            ]);

            return response()->json([
                'data' => $locked->fresh(['donor', 'latestAppointment']),
            ]);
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
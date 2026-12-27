<?php

namespace App\Http\Controllers\Api\V1;

use App\AppointmentService;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\VoluntaryRequest;
use App\Support\DonationWaitingPeriod;
use App\Services\BloodRequestCoordination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class VoluntaryRequestController extends Controller
{
    public function __construct(
        private readonly BloodRequestCoordination $coordination,
        private readonly AppointmentService $appointments
    ) {}

    public function index(Request $request): JsonResponse
    {
        $items = VoluntaryRequest::query()
            ->with(['bank', 'latestAppointment'])
            ->where('donor_id', $request->user()->id)
            ->latest('id')
            ->paginate(15);

        return response()->json(VoluntaryRequest::page($items));
    }

    public function active(Request $request): JsonResponse
    {
        $active = VoluntaryRequest::query()
            ->with(['bank', 'latestAppointment'])
            ->where('donor_id', $request->user()->id)
            ->whereIn('status', [
                VoluntaryRequest::STATUS_PENDING,
                VoluntaryRequest::STATUS_ACCEPTED,
            ])
            ->latest('id')
            ->first();

        return response()->json([
            'data' => $active?->details(),
        ]);
    }

    public function show(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        if ($voluntaryRequest->donor_id !== $request->user()->id) {
            abort(404);
        }

        $voluntaryRequest->loadMissing(['bank', 'latestAppointment']);

        return response()->json([
            'data' => $voluntaryRequest->details(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bank_id' => ['required', 'integer', 'exists:blood_banks,id'],
            'kind' => ['required', 'in:donation,blood_type_check'],
            'wants_to_donate' => ['sometimes', 'boolean', 'prohibited_unless:kind,blood_type_check'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        return DB::transaction(function () use ($data, $request) {
            $bank = BloodBank::lockForUpdate()->find($data['bank_id']);
            $donor = $this->appointments->donor($request->user()->id, $data['kind'] === 'donation');
            if (! empty($data['wants_to_donate']) && DonationWaitingPeriod::forDate($donor->donorProfile->last_donation_date?->toDateString())['is_blocked']) {
                throw new ConflictHttpException('DONATION_WAITING_PERIOD: يمكنك طلب الفحص خلال فترة الانتظار.');
            }

            if (! $bank || $bank->status !== 'active' || blank($bank->city) || $bank->city !== $donor->donorProfile->city) {
                throw ValidationException::withMessages(['bank_id' => 'اختر مؤسسة نشطة من مدينتك.']);
            }
            if ($this->coordination->hasCommitment($donor->id)) {
                throw new ConflictHttpException('ACTIVE_COMMITMENT: لديك تنسيق نشط بالفعل.');
            }

            $voluntary = VoluntaryRequest::create([
                'donor_id' => $donor->id,
                'bank_id' => $bank->id,
                'kind' => $data['kind'],
                'wants_to_donate' => (bool) ($data['wants_to_donate'] ?? false),
                'status' => VoluntaryRequest::STATUS_PENDING,
                'notes' => $data['notes'] ?? null,
                'version' => 1,
            ]);

            $this->appointments->event($voluntary, $donor, 'تم إرسال طلبك للمؤسسة');

            return response()->json([
                'data' => $voluntary->details(),
            ], 201);
        });
    }

    public function cancel(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'min:5', 'max:400'],
        ]);

        return DB::transaction(function () use ($request, $voluntaryRequest, $data) {
            abort_unless($voluntaryRequest->donor_id === $request->user()->id, 404);
            $this->appointments->donor($request->user()->id, false);
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($voluntaryRequest->id);

            if ($locked->donor_id !== $request->user()->id) {
                abort(404);
            }

            $locked->checkVersion((int) $data['expected_version']);

            if (! $locked->isActive()) {
                throw new ConflictHttpException('REQUEST_CLOSED: الطلب مغلق بالفعل.');
            }

            $locked->update([
                'status' => VoluntaryRequest::STATUS_CANCELLED,
                'decision_reason' => $data['reason'] ?? null,
                'decided_by' => $request->user()->id,
                'decided_at' => now(),
                'version' => $locked->version + 1,
            ]);

            if ($slot = $locked->latestAppointment) {
                $this->appointments->finish($slot, $request->user());
            }
            $this->appointments->event($locked, $request->user(), 'تراجع المتبرع عن الطلب');
            $this->coordination->refreshDonor($request->user()->fresh());

            return response()->json([
                'data' => $locked->details(),
            ]);
        });
    }

    public function respondAppointment(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        return response()->json(['data' => $this->appointments->voluntary($request, $voluntaryRequest, true)]);
    }
}

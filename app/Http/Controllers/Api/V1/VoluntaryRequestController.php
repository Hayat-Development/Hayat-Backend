<?php

namespace App\Http\Controllers\Api\V1;

use App\AppointmentService;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\VoluntaryRequest;
use App\Services\BloodRequestCoordination;
use App\Support\DonationWaitingPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        return response()->json($items);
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
            'data' => $active,
        ]);
    }

    public function show(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        if ($voluntaryRequest->donor_id !== $request->user()->id) {
            abort(404);
        }

        $voluntaryRequest->loadMissing(['bank', 'latestAppointment']);

        return response()->json([
            'data' => $voluntaryRequest,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bank_id' => ['required', 'integer', 'exists:blood_banks,id'],
            'kind' => ['required', 'in:donation,blood_type_check'],
            'notes' => ['nullable', 'string', 'max:400'],
        ]);

        $donor = $request->user()->loadMissing('donorProfile');

        return DB::transaction(function () use ($data, $donor) {
            // قفل سجل المتبرع لمنع سباق الطلبات المتزامنة
            DB::table('users')->where('id', $donor->id)->lockForUpdate()->first();

            if ($this->coordination->hasCommitment($donor->id)) {
                throw new ConflictHttpException('ACTIVE_COMMITMENT: لديك تنسيق أو طلب نشط بالفعل.');
            }

            if ($data['kind'] === VoluntaryRequest::KIND_DONATION) {
                $lastDonation = $donor->donorProfile?->last_donation_date?->toDateString();
                $waiting = DonationWaitingPeriod::forDate($lastDonation);
                if (! empty($waiting['is_blocked'])) {
                    throw new ConflictHttpException('DONATION_WAITING_PERIOD: لا يمكنك طلب تبرع خلال فترة الانتظار (90 يوماً).');
                }
            }

            $bank = BloodBank::query()->findOrFail($data['bank_id']);

            if (isset($bank->is_active) && ! $bank->is_active) {
                abort(422, 'المؤسسة المختارة غير نشطة.');
            }

            $voluntary = VoluntaryRequest::create([
                'donor_id' => $donor->id,
                'bank_id' => $bank->id,
                'kind' => $data['kind'],
                'status' => VoluntaryRequest::STATUS_PENDING,
                'notes' => $data['notes'] ?? null,
                'version' => 1,
            ]);

            return response()->json([
                'data' => $voluntary->load('bank'),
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
            $locked = VoluntaryRequest::query()->lockForUpdate()->findOrFail($voluntaryRequest->id);

            if ($locked->donor_id !== $request->user()->id) {
                abort(404);
            }

            if ($locked->version !== (int) $data['expected_version']) {
                throw new ConflictHttpException('STALE_VOLUNTARY_REQUEST: تم تحديث الطلب من جلسة أخرى.');
            }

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

            $this->appointments->cancelForVoluntary($locked->id);

            return response()->json([
                'data' => $locked->fresh(['bank', 'latestAppointment']),
            ]);
        });
    }

    public function respondAppointment(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        $data = $request->validate([
            'expected_version' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'in:accepted,change_requested'],
            'requested_at' => ['nullable', 'date'],
        ]);

        $result = $this->appointments->replyForVoluntary(
            request: $voluntaryRequest,
            donor: $request->user(),
            status: $data['status'],
            expectedVersion: (int) $data['expected_version'],
            requestedAtIso: $data['requested_at'] ?? null
        );

        return response()->json([
            'data' => [
                'request' => $result['request']->load('bank'),
                'appointment' => $result['appointment'],
            ],
        ]);
    }
}
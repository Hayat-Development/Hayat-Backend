<?php

namespace App\Http\Controllers\Api\V1;

use App\AppointmentService;
use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\BloodTypeResult;
use App\Models\User;
use App\Models\VoluntaryRequest;
use App\Services\BloodRequestCoordination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BloodTypeVerificationController extends Controller
{
    private const BLOOD_TYPES = ['O-', 'O+', 'A-', 'A+', 'B-', 'B+', 'AB-', 'AB+'];

    public function __construct(private AppointmentService $appointments, private BloodRequestCoordination $coordination) {}

    public function linked(Request $request, VoluntaryRequest $voluntaryRequest): JsonResponse
    {
        return $this->record($request, $voluntaryRequest->donor_id, $voluntaryRequest->id);
    }

    public function independent(Request $request, int $id): JsonResponse
    {
        return $this->record($request, $id, null);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->role === UserRole::BloodBankRep, 403);
        $ids = $request->validate(['donor_id' => 'required|integer', 'voluntary_request_id' => 'nullable|integer']);

        return $this->record($request, $ids['donor_id'], $ids['voluntary_request_id'] ?? null, true);
    }

    private function record(Request $request, ?int $id, ?int $requestId, bool $legacy = false): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->role === UserRole::BloodBankRep && $actor->isActive(), 403);
        abort_unless($id, 404);
        $data = $request->validate([
            'donor_id' => $legacy ? 'integer' : 'prohibited',
            'voluntary_request_id' => $legacy ? 'nullable|integer' : 'prohibited',
            'expected_version' => $requestId ? 'required|integer|min:1' : 'prohibited',
            'profile_version' => $requestId ? 'prohibited' : ($legacy ? 'sometimes|integer|min:1' : 'required|integer|min:1'),
            'blood_type' => ['required', 'string', 'in:'.implode(',', self::BLOOD_TYPES)],
            'reference' => ['required', 'string', 'min:3', 'max:80'],
            'exam_confirmed' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'min:5', 'max:400'],
        ]);

        if (! $data['exam_confirmed']) {
            throw ValidationException::withMessages([
                'exam_confirmed' => ['يجب تأكيد إجراء الفحص المخبري قبل اعتماد الفصيلة.'],
            ]);
        }

        return DB::transaction(function () use ($data, $actor, $id, $requestId) {
            $bank = $actor->bloodBank()->where('status', 'active')->lockForUpdate()->first();
            abort_unless($bank, 403);
            $bankId = $bank->id;
            $donor = User::where('role', UserRole::Donor->value)->lockForUpdate()->findOrFail($id);
            abort_unless($donor->isActive() && $donor->email_verified_at, 404);
            $profile = $donor->donorProfile()->lockForUpdate()->firstOrFail();
            $voluntaryRequest = null;
            if ($requestId) {
                $voluntaryRequest = VoluntaryRequest::where('bank_id', $bankId)->where('donor_id', $id)
                    ->lockForUpdate()->findOrFail($requestId);
            } else {
                abort_unless($profile->visible_to_banks && filled($bank->city) && $bank->city === $profile->city, 404);
            }

            // معالجة التكرار بنفس المرجع للمؤسسة والمتبرع نفسه
            $existing = BloodTypeResult::query()
                ->where('bank_id', $bankId)
                ->where('donor_id', $donor->id)
                ->where('reference', $data['reference'])
                ->first();

            if ($existing) {
                if ($existing->blood_type !== $data['blood_type'] || $existing->voluntary_request_id !== $requestId
                    || $existing->reason !== ($data['reason'] ?? null)) {
                    throw new ConflictHttpException('REFERENCE_CONFLICT: المرجع مسجل بنتيجة مختلفة.');
                }

                return response()->json([
                    'data' => $existing,
                    'idempotent' => true,
                ], 200);
            }

            if ($voluntaryRequest) {
                $voluntaryRequest->checkVersion((int) $data['expected_version']);
                if ($voluntaryRequest->status !== 'accepted' || $voluntaryRequest->latestAppointment?->status !== 'accepted') {
                    throw new ConflictHttpException('REQUEST_CLOSED: يلزم طلب مقبول وموعد مؤكد.');
                }
            } elseif ((int) ($data['profile_version'] ?? 1) !== $profile->profile_version) {
                throw new ConflictHttpException('STALE_PROFILE: حدّث ملف المتبرع.');
            }
            $previousType = $profile->blood_type;
            if ($previousType && $previousType !== $data['blood_type'] && empty($data['reason'])) {
                throw ValidationException::withMessages([
                    'reason' => ['سبب التصحيح مطلوب عند تعديل فصيلة دم مسجلة مسبقاً.'],
                ]);
            }

            $nextVersion = $profile->profile_version + 1;

            $result = BloodTypeResult::create([
                'voluntary_request_id' => $voluntaryRequest?->id,
                'donor_id' => $donor->id,
                'bank_id' => $bankId,
                'verified_by' => $actor->id,
                'blood_type' => $data['blood_type'],
                'previous_blood_type' => $previousType,
                'reference' => $data['reference'],
                'exam_confirmed' => true,
                'reason' => $data['reason'] ?? null,
                'profile_version' => $nextVersion,
                'verified_at' => now(),
            ]);

            $profile->forceFill([
                'blood_type' => $data['blood_type'],
                'blood_type_status' => BloodTypeStatus::Verified,
                'blood_type_verified_at' => $result->verified_at,
                'blood_type_verified_by_user_id' => $actor->id,
                'blood_type_verified_by_blood_bank_id' => $bankId,
                'profile_version' => $nextVersion,
            ])->save();

            if ($voluntaryRequest && $voluntaryRequest->kind === VoluntaryRequest::KIND_BLOOD_TYPE_CHECK) {
                $voluntaryRequest->update([
                    'status' => VoluntaryRequest::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'version' => $voluntaryRequest->version + 1,
                ]);
                $this->appointments->finish($voluntaryRequest->latestAppointment, $actor, 'completed');
                $this->appointments->event($voluntaryRequest, $actor, 'اكتمل فحص الفصيلة');
            }

            $this->appointments->audit($actor, 'blood_type_verified', $result->only(
                'id', 'donor_id', 'bank_id', 'voluntary_request_id', 'previous_blood_type', 'blood_type', 'profile_version'
            ));
            $this->coordination->accountNotice($id, 'blood_type_verified', 'تم اعتماد فصيلة دمك',
                "اعتمدت {$bank->name} فصيلة دمك {$profile->blood_type}.", $nextVersion, $requestId);
            $this->coordination->refreshDonor($donor->fresh());

            return response()->json([
                'data' => $result,
                'idempotent' => false,
            ], 201);
        });
    }
}

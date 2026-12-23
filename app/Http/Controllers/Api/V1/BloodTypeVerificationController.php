<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\BloodTypeResult;
use App\Models\User;
use App\Models\VoluntaryRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BloodTypeVerificationController extends Controller
{
    private const BLOOD_TYPES = ['O-', 'O+', 'A-', 'A+', 'B-', 'B+', 'AB-', 'AB+'];

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $roleValue = $actor?->role instanceof UserRole ? $actor->role->value : (string) ($actor?->role ?? '');

        if ($roleValue !== UserRole::BloodBankRep->value) {
            abort(403, 'اعتماد نتيجة الفحص متاح للممثل الرسمي فقط.');
        }

        $data = $request->validate([
            'donor_id' => ['required', 'integer', 'exists:users,id'],
            'voluntary_request_id' => ['nullable', 'integer', 'exists:voluntary_requests,id'],
            'blood_type' => ['required', 'string', 'in:' . implode(',', self::BLOOD_TYPES)],
            'reference' => ['required', 'string', 'min:3', 'max:80'],
            'exam_confirmed' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'min:5', 'max:400'],
        ]);

        if (! $data['exam_confirmed']) {
            throw ValidationException::withMessages([
                'exam_confirmed' => ['يجب تأكيد إجراء الفحص المخبري قبل اعتماد الفصيلة.'],
            ]);
        }

        $bankId = $actor->bank_id ?? $actor->blood_bank_id ?? null;
        if (! $bankId) {
            abort(403, 'الحساب غير مرتبط بمؤسسة.');
        }

        return DB::transaction(function () use ($data, $actor, $bankId) {
            $voluntaryRequest = null;
            if (! empty($data['voluntary_request_id'])) {
                $voluntaryRequest = VoluntaryRequest::query()
                    ->lockForUpdate()
                    ->findOrFail($data['voluntary_request_id']);

                if ((int) $voluntaryRequest->bank_id !== (int) $bankId || (int) $voluntaryRequest->donor_id !== (int) $data['donor_id']) {
                    abort(404);
                }
            }

            $donor = User::with('donorProfile')->lockForUpdate()->findOrFail($data['donor_id']);
            $profile = $donor->donorProfile;

            // معالجة التكرار بنفس المرجع للمؤسسة والمتبرع نفسه
            $existing = BloodTypeResult::query()
                ->where('bank_id', $bankId)
                ->where('donor_id', $donor->id)
                ->where('reference', $data['reference'])
                ->first();

            if ($existing) {
                return response()->json([
                    'data' => $existing,
                    'idempotent' => true,
                ], 200);
            }

            $previousType = $profile?->blood_type;
            $wasVerified = $profile?->blood_type_status === BloodTypeStatus::Verified;

            if ($wasVerified && $previousType && $previousType !== $data['blood_type'] && empty($data['reason'])) {
                throw ValidationException::withMessages([
                    'reason' => ['سبب التصحيح مطلوب عند تعديل فصيلة دم موثقة مسبقاً.'],
                ]);
            }

            $nextVersion = (int) ($profile?->profile_version ?? 0) + 1;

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

            if ($profile) {
                $profile->update([
                    'blood_type' => $data['blood_type'],
                    'blood_type_status' => BloodTypeStatus::Verified,
                    'profile_version' => $nextVersion,
                ]);
            }

            if ($voluntaryRequest && $voluntaryRequest->kind === VoluntaryRequest::KIND_BLOOD_TYPE_CHECK) {
                $voluntaryRequest->update([
                    'status' => VoluntaryRequest::STATUS_COMPLETED,
                    'completed_at' => now(),
                    'version' => $voluntaryRequest->version + 1,
                ]);
            }

            return response()->json([
                'data' => $result,
                'idempotent' => false,
            ], 201);
        });
    }
}
<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\DonorProfileResource;
use App\Models\User;
use App\Support\Digits;
use App\Support\DonationWaitingPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DonorProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $user = User::query()->sharedLock()->findOrFail($request->user()->id);
            $user->load(['donorProfile.bloodTypeVerifiedByBank:id,name', 'donorEmailChange']);
            abort_unless($user->donorProfile, 404);

            return (new DonorProfileResource($user))->response()->header('Cache-Control', 'private, no-store');
        });
    }

    public function update(Request $request): JsonResponse
    {
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => Digits::normalize($request->input('phone'))]);
        }

        $today = CarbonImmutable::today(DonationWaitingPeriod::TIMEZONE);
        $data = $request->validate([
            'profile_version' => ['required', 'integer', 'min:1'],
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'phone' => ['sometimes', 'required', 'string', 'regex:/^059[0-9]{7}$/',
                Rule::unique(User::class)->ignore($request->user()->id)],
            'city' => ['sometimes', 'required', 'string', 'max:100', Rule::in(array_keys(config('hayat_locations')))],
            'area' => ['sometimes', 'required', 'string', 'max:100'],
            'blood_type' => ['sometimes', 'nullable', Rule::in(['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'])],
            'last_donation_date' => ['sometimes', 'nullable', 'date_format:Y-m-d',
                'before_or_equal:'.$today->toDateString(), 'after_or_equal:'.$today->subYearsNoOverflow(10)->toDateString()],
            'email' => ['missing'],
            'blood_type_source' => ['missing'],
            'blood_type_status' => ['missing'],
            'blood_type_locked' => ['missing'],
            'blood_type_verified_by_blood_bank_id' => ['missing'],
            'blood_type_verified_by_user_id' => ['missing'],
            'blood_type_verified_at' => ['missing'],
        ]);

        try {
            return $this->save($request, $data);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['phone' => ['رقم الجوال مستخدم مسبقًا.']]);
        }
    }

    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'profile_version' => ['required', 'integer', 'min:1'],
            'is_available' => ['sometimes', 'required', 'boolean'],
            'visible_to_banks' => ['sometimes', 'required', 'boolean'],
            'notify_enabled' => ['sometimes', 'required', 'boolean'],
        ]);

        return $this->save($request, $data);
    }

    private function save(Request $request, array $data): JsonResponse
    {
        return DB::transaction(function () use ($request, $data): JsonResponse {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            $profile = $user->donorProfile()->lockForUpdate()->firstOrFail();

            if ((int) $data['profile_version'] !== $profile->profile_version) {
                return response()->json([
                    'message' => 'تم تعديل الملف من جلسة أخرى. حدّث البيانات وحاول مجددًا.',
                    'code' => 'STALE_PROFILE',
                    'data' => ['current_version' => $profile->profile_version],
                ], 409);
            }

            if (array_key_exists('blood_type', $data) && $data['blood_type'] !== $profile->blood_type) {
                if ($profile->blood_type_status === BloodTypeStatus::Verified) {
                    $this->audit($user, 'DONOR_BLOOD_TYPE_CHANGE_REJECTED', 'Institution-verified blood type');

                    return response()->json([
                        'message' => 'فصيلة الدم مسجلة من المؤسسة ولا يمكن تعديلها من حساب المتبرع.',
                        'code' => 'BLOOD_TYPE_LOCKED',
                        'errors' => ['blood_type' => ['فصيلة الدم الموثّقة للقراءة فقط.']],
                    ], 422);
                }

                $profile->blood_type_status = $data['blood_type'] === null
                    ? BloodTypeStatus::Unknown : BloodTypeStatus::SelfReported;
            }

            if (isset($data['city']) || isset($data['area'])) {
                $city = $data['city'] ?? $profile->city;
                $area = $data['area'] ?? $profile->area;
                $areas = config('hayat_locations');
                if (! in_array($area, $areas[$city] ?? [], true)) {
                    throw ValidationException::withMessages(['area' => ['اختر منطقة تابعة للمدينة المحددة.']]);
                }
            }

            $user->fill(Arr::only($data, ['name', 'phone']));
            $profile->fill(Arr::except($data, ['profile_version', 'name', 'phone']));
            $audited = array_intersect(array_keys($profile->getDirty()), ['blood_type', 'last_donation_date']);

            if ($user->isDirty() || $profile->isDirty()) {
                $user->save();
                $profile->profile_version++;
                $profile->save();
            }
            if ($audited !== []) {
                $this->audit($user, 'DONOR_PROFILE_UPDATED', implode(', ', $audited));
            }

            $profile->load('bloodTypeVerifiedByBank:id,name');
            $user->setRelation('donorProfile', $profile)->load('donorEmailChange');

            return (new DonorProfileResource($user))
                ->additional(['message' => 'تم حفظ التعديلات بنجاح.'])->response();
        });
    }

    private function audit(User $user, string $action, string $description): void
    {
        DB::table('audit_logs')->insert([
            'user_id' => $user->id,
            'action' => $action,
            'description' => $description,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

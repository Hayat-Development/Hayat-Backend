<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\Donation;
use App\Models\User;
use App\Services\BloodRequestCoordination;
use App\Support\Digits;
use App\Support\DonationWaitingPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class BankDonorHistoryController extends Controller
{
    public function lookup(Request $request): JsonResponse
    {
        $city = $request->user()->bloodBank()->value('city');
        if (blank($city)) {
            return response()->json(['code' => 'BANK_PROFILE_INCOMPLETE', 'message' => 'يحتاج مدير النظام إلى تحديد مدينة المؤسسة لعرض المتبرعين.'], 422);
        }
        if (! $request->has('phone') || $request->has('q')) {
            $data = $request->validate([
                'q' => ['nullable', 'string', 'min:2', 'max:120'],
                'field' => ['sometimes', 'in:all,name,blood_type,phone,area'],
                'pending' => ['sometimes', 'boolean'],
                'page' => ['sometimes', 'integer', 'min:1'],
            ]);
            $term = Digits::normalize($data['q'] ?? '');
            $phone = preg_replace('/[\s()-]/', '', $term);
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query = $this->donors($city)->with('donorProfile');
            if ($term !== '') {
                match ($data['field'] ?? 'all') {
                    'name' => $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]),
                    'blood_type' => $query->whereHas('donorProfile', fn (Builder $profile) => $profile->where('blood_type', strtoupper($term))),
                    'phone' => ctype_digit($phone) ? $query->where('phone', 'like', '%'.$phone.'%') : $query->whereRaw('1 = 0'),
                    'area' => $query->whereHas('donorProfile', fn (Builder $profile) => $profile->where('area', $term)),
                    default => $query->where(function (Builder $query) use ($term, $phone, $pattern): void {
                        $query->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])
                            ->orWhereHas('donorProfile', fn (Builder $profile) => $profile
                                ->where('blood_type', strtoupper($term))
                                ->orWhereRaw("area LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw("city LIKE ? ESCAPE '!'", [$pattern]));
                        if (ctype_digit($phone)) {
                            $query->orWhere('phone', 'like', '%'.$phone.'%');
                        }
                    }),
                };
            }
            $page = $query->leftJoin('donor_profiles', 'donor_profiles.user_id', '=', 'users.id')
                ->when($request->boolean('pending'), fn (Builder $query) => $query
                    ->where('donor_profiles.blood_type_status', '<>', BloodTypeStatus::Verified->value))
                ->select('users.*')
                ->orderByRaw('CASE WHEN donor_profiles.blood_type_status <> ? THEN 0 ELSE 1 END', [BloodTypeStatus::Verified->value])
                ->latest('users.created_at')->orderByDesc('users.id')->paginate(20);

            return response()->json([
                'data' => $page->getCollection()->map(fn (User $donor) => $this->format($donor)),
                'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'last_page' => $page->lastPage()],
            ]);
        }

        $request->merge(['phone' => Digits::normalize($request->string('phone')->toString())]);
        $data = $request->validate(['phone' => ['required', 'digits:10']]);
        $donor = $this->donors($city)->where('phone', $data['phone'])->firstOrFail();

        return response()->json(['data' => $this->format($donor)]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $city = $request->user()->bloodBank()->value('city');
        abort_if(blank($city), 404);
        $donor = $this->donors($city)->with('donorProfile')->findOrFail($id);

        return response()->json(['data' => $this->format($donor)]);
    }

    public function update(Request $request, int $id, BloodRequestCoordination $coordination): JsonResponse
    {
        $data = $request->validate([
            'history_status' => ['required_without:blood_type', 'in:recorded,never_donated'],
            'blood_type' => ['sometimes', 'required', 'in:O-,O+,A-,A+,B-,B+,AB-,AB+'],
            'last_donation_date' => ['required_if:history_status,recorded', 'prohibited_unless:history_status,recorded',
                'nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(DonationWaitingPeriod::TIMEZONE)->toDateString()],
        ]);
        if ((isset($data['blood_type']) || isset($data['history_status'])) && $request->user()->role !== UserRole::BloodBankRep) {
            return response()->json(['code' => 'FORBIDDEN_ROLE', 'message' => 'اعتماد الفصيلة وسجل التبرع من صلاحية الممثل الرسمي.'], 403);
        }

        return DB::transaction(function () use ($request, $id, $data, $coordination): JsonResponse {
            $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->find($request->user()->blood_bank_id);
            if (! $bank) {
                return response()->json(['code' => 'BANK_SUSPENDED', 'message' => 'المؤسسة غير متاحة.'], 403);
            }
            $donor = $this->donors($bank->city)->lockForUpdate()->findOrFail($id);
            $profile = $donor->donorProfile()->where('visible_to_banks', true)->where('city', $bank->city)->lockForUpdate()->firstOrFail();
            if (isset($data['history_status']) && $profile->donation_history_verified_at !== null) {
                throw new ConflictHttpException('DONATION_HISTORY_LOCKED: سجل آخر تبرع معتمد مسبقًا.');
            }
            $previous = $profile->last_donation_date?->toDateString();
            $previousType = $profile->blood_type;
            $newApproval = isset($data['blood_type'])
                && ($profile->blood_type_status !== BloodTypeStatus::Verified || $data['blood_type'] !== $previousType);
            $date = isset($data['history_status']) ? ($data['last_donation_date'] ?? null) : $previous;
            $profile->forceFill([
                ...(isset($data['history_status']) ? ['last_donation_date' => $date, 'donation_history_verified_at' => now()] : []),
                ...(isset($data['blood_type']) ? [
                    'blood_type' => $data['blood_type'],
                    'blood_type_status' => BloodTypeStatus::Verified,
                    'blood_type_verified_at' => now(),
                    'blood_type_verified_by_user_id' => $request->user()->id,
                    'blood_type_verified_by_blood_bank_id' => $bank->id,
                ] : []),
                'profile_version' => $profile->profile_version + 1,
            ])->save();
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id, 'action' => 'RECORD_DONOR_HISTORY',
                'description' => json_encode(['bank_id' => $bank->id, 'donor_id' => $id,
                    'previous_date' => $previous, 'date' => $date, 'history_status' => $data['history_status'] ?? null,
                    'previous_blood_type' => $previousType, 'verified_blood_type' => $data['blood_type'] ?? null], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $donor->setRelation('donorProfile', $profile);
            if ($newApproval) {
                $coordination->accountNotice($donor->id, 'blood_type_verified', 'تم اعتماد فصيلة دمك',
                    "اعتمدت {$bank->name} فصيلة دمك {$profile->blood_type}.", $profile->profile_version);
            }
            $coordination->refreshDonor($donor);

            return response()->json(['data' => $this->format($donor)]);
        }, 3);
    }

    private function donors(?string $city): Builder
    {
        return User::query()->where('role', UserRole::Donor->value)->where('status', UserStatus::Active->value)
            ->whereNotNull('email_verified_at')->whereHas('donorProfile', fn ($profile) => $profile
                ->where('visible_to_banks', true)->where('city', $city)->whereNotNull('city'));
    }

    private function format(User $donor): array
    {
        $profile = $donor->donorProfile;
        $verified = $profile->donation_history_verified_at !== null;
        $date = $profile->last_donation_date?->toDateString();

        return [
            'id' => $donor->id, 'name' => $donor->name, 'phone' => $donor->phone,
            'can_record_donation' => Donation::eligibleProfile($profile)
                && ! app(BloodRequestCoordination::class)->hasCommitment($donor->id),
            'profile_version' => $profile->profile_version, 'blood_type' => $profile->blood_type, 'city' => $profile->city, 'area' => $profile->area,
            'blood_type_verified' => $profile->blood_type_status === BloodTypeStatus::Verified,
            'last_donation_date' => $date,
            'history_status' => $verified ? ($date ? 'recorded' : 'never_donated') : 'unverified',
            'waiting' => DonationWaitingPeriod::forDate($date),
        ];
    }
}

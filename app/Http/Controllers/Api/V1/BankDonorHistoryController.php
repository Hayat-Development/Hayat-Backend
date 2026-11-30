<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\BloodBank;
use App\Models\User;
use App\Support\Digits;
use App\Support\DonationWaitingPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BankDonorHistoryController extends Controller
{
    public function lookup(Request $request): JsonResponse
    {
        $request->merge(['phone' => Digits::normalize($request->string('phone')->toString())]);
        $data = $request->validate(['phone' => ['required', 'digits:10']]);
        $donor = $this->donors()->where('phone', $data['phone'])->firstOrFail();

        return response()->json(['data' => $this->format($donor)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'history_status' => ['required', 'in:recorded,never_donated'],
            'last_donation_date' => ['required_if:history_status,recorded', 'prohibited_if:history_status,never_donated',
                'nullable', 'date_format:Y-m-d', 'before_or_equal:'.now(DonationWaitingPeriod::TIMEZONE)->toDateString()],
        ]);

        return DB::transaction(function () use ($request, $id, $data): JsonResponse {
            $bank = BloodBank::query()->where('status', 'active')->lockForUpdate()->find($request->user()->blood_bank_id);
            if (! $bank) {
                return response()->json(['code' => 'BANK_SUSPENDED', 'message' => 'المؤسسة غير متاحة.'], 403);
            }
            $donor = $this->donors()->lockForUpdate()->findOrFail($id);
            $profile = $donor->donorProfile()->where('visible_to_banks', true)->lockForUpdate()->firstOrFail();
            $previous = $profile->last_donation_date?->toDateString();
            $date = $data['last_donation_date'] ?? null;
            $profile->forceFill([
                'last_donation_date' => $date,
                'donation_history_verified_at' => now(),
                'profile_version' => $profile->profile_version + 1,
            ])->save();
            DB::table('audit_logs')->insert([
                'user_id' => $request->user()->id, 'action' => 'RECORD_DONOR_HISTORY',
                'description' => json_encode(['bank_id' => $bank->id, 'donor_id' => $id,
                    'previous_date' => $previous, 'date' => $date, 'history_status' => $data['history_status']], JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return response()->json(['data' => $this->format($donor->setRelation('donorProfile', $profile))]);
        });
    }

    private function donors(): Builder
    {
        return User::query()->where('role', UserRole::Donor->value)->where('status', UserStatus::Active->value)
            ->whereNotNull('email_verified_at')->whereHas('donorProfile', fn ($profile) => $profile->where('visible_to_banks', true));
    }

    private function format(User $donor): array
    {
        $profile = $donor->donorProfile;
        $verified = $profile->donation_history_verified_at !== null;
        $date = $profile->last_donation_date?->toDateString();

        return [
            'id' => $donor->id, 'name' => $donor->name, 'phone' => $donor->phone,
            'last_donation_date' => $date,
            'history_status' => $verified ? ($date ? 'recorded' : 'never_donated') : 'unverified',
            'waiting' => DonationWaitingPeriod::forDate($date),
        ];
    }
}

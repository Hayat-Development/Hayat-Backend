<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Donation;

use App\Enums\BloodTypeStatus;
use App\Support\DonationWaitingPeriod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DonorProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $profile = $this->donorProfile;
        $bank = $profile->bloodTypeVerifiedByBank;
        $change = $this->donorEmailChange;
        $lastDonationDate = $profile->last_donation_date?->toDateString();
        $historyVerified = $profile->donation_history_verified_at !== null;
        $waiting = DonationWaitingPeriod::forDate($lastDonationDate);
        $areas = config('hayat_locations');

        return [
            ...Donation::summary($profile->user_id),
            'name' => $this->name,
            'email' => $this->email,
            'pending_email' => $change?->expires_at->isFuture() ? $change->pending_email : null,
            'phone' => $this->phone,
            'blood_type' => $profile->blood_type,
            'blood_type_source' => match ($profile->blood_type_status) {
                BloodTypeStatus::Unknown => 'unknown',
                BloodTypeStatus::SelfReported => 'self_reported',
                BloodTypeStatus::Verified => 'institution',
            },
            'blood_type_locked' => $profile->blood_type_status === BloodTypeStatus::Verified,
            'blood_type_verified_by' => $bank ? ['id' => $bank->id, 'name' => $bank->name] : null,
            'blood_type_verified_at' => $profile->blood_type_verified_at?->toISOString(),
            'city' => $profile->city,
            'area' => $profile->area,
            'location_supported' => in_array($profile->area, $areas[$profile->city] ?? [], true),
            'last_donation_date' => $lastDonationDate,
            'donation_history_status' => ! $historyVerified ? 'unverified' : ($lastDonationDate ? 'recorded' : 'never_donated'),
            'eligible_for_coordination' => $historyVerified && $profile->blood_type_status === BloodTypeStatus::Verified
                && ! $waiting['is_blocked'] && $profile->is_available && $profile->visible_to_banks,
            'is_available' => $profile->is_available,
            'visible_to_banks' => $profile->visible_to_banks,
            'notify_enabled' => $profile->notify_enabled,
            'waiting' => $waiting,
            'profile_version' => $profile->profile_version,
        ];
    }
}

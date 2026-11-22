<?php

namespace App\Http\Resources\Api\V1;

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
        $areas = config('hayat_locations');

        return [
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
            'is_available' => $profile->is_available,
            'visible_to_banks' => $profile->visible_to_banks,
            'notify_enabled' => $profile->notify_enabled,
            'waiting' => DonationWaitingPeriod::forDate($lastDonationDate),
            'profile_version' => $profile->profile_version,
        ];
    }
}

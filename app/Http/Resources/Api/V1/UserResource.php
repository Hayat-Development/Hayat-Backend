<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\UserRole;
use App\Support\NationalIdProtector;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $membership = $this->resource->relationLoaded('organizationMembership') ? $this->organizationMembership : null;
        $organization = $membership && $membership->relationLoaded('organization') ? $membership->organization : null;
        $bank = $this->resource->relationLoaded('bloodBank') ? $this->bloodBank : null;

        return [
            'id' => $this->id, 'name' => $this->name, 'email' => $this->email, 'phone' => $this->phone,
            'national_id_masked' => app(NationalIdProtector::class)->mask($this->national_id),
            'role' => $this->role->value, 'status' => $this->status->value,
            'email_verified_at' => $this->email_verified_at?->toISOString(),
            'dashboard_key' => match ($this->role) {
                UserRole::Donor => 'donor',
                UserRole::SystemAdmin => 'system_admin',
                UserRole::OrganizationRepresentative, UserRole::BloodBankRep, UserRole::BankStaff => 'organization',
            },
            'blood_bank' => $bank ? [
                'id' => $bank->id, 'name' => $bank->name, 'status' => $bank->status,
            ] : null,
            'donor_profile' => $this->whenLoaded('donorProfile', fn (): array => [
                'blood_type' => $this->donorProfile->blood_type,
                'blood_type_status' => $this->donorProfile->blood_type_status->value,
                'city' => $this->donorProfile->city, 'area' => $this->donorProfile->area,
                'last_donation_date' => $this->donorProfile->last_donation_date?->format('Y-m-d'),
            ]),
            'organization' => $organization ? [
                'id' => $organization->id, 'name' => $organization->name,
                'status' => $organization->status->value,
                'is_primary_representative' => $organization->primary_representative_id === $this->id,
            ] : null,
        ];
    }
}

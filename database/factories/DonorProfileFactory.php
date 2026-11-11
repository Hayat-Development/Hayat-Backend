<?php

namespace Database\Factories;

use App\Enums\BloodTypeStatus;
use App\Models\DonorProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DonorProfile>
 */
class DonorProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'blood_type' => null,
            'blood_type_status' => BloodTypeStatus::Unknown,
            'city' => 'غزة',
            'area' => 'الرمال',
            'last_donation_date' => null,
        ];
    }
}

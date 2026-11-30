<?php

namespace Tests\Feature\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Enums\UserStatus;
use App\Models\BloodBank;
use App\Models\DonorProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonorProfileTest extends TestCase
{
    use RefreshDatabase;

    private const PROFILE = '/api/v1/donor/profile';

    public function test_two_devices_share_saved_data_and_stale_writes_are_rejected(): void
    {
        $donor = User::factory()->create();
        DonorProfile::factory()->for($donor)->create();
        $phoneToken = $donor->createToken('phone')->plainTextToken;
        $desktopToken = $donor->createToken('desktop')->plainTextToken;

        $this->withToken($phoneToken)->getJson(self::PROFILE)->assertOk()
            ->assertJsonPath('data.profile_version', 1);
        $this->patchJson(self::PROFILE, ['profile_version' => 1, 'name' => 'اسم جديد'])
            ->assertOk()->assertJsonPath('data.profile_version', 2);

        $this->app['auth']->forgetGuards();
        $this->withToken($desktopToken)->getJson(self::PROFILE)->assertOk()
            ->assertJsonPath('data.name', 'اسم جديد')->assertJsonPath('data.profile_version', 2);
        $this->patchJson('/api/v1/donor/preferences', ['profile_version' => 1, 'is_available' => false])
            ->assertConflict()->assertJsonPath('code', 'STALE_PROFILE')
            ->assertJsonPath('data.current_version', 2);
        $this->patchJson('/api/v1/donor/preferences', [
            'profile_version' => 2, 'is_available' => false, 'visible_to_banks' => false, 'notify_enabled' => false,
        ])->assertOk()->assertJsonPath('data.profile_version', 3)
            ->assertJsonPath('data.is_available', false)->assertJsonPath('data.visible_to_banks', false)
            ->assertJsonPath('data.notify_enabled', false);

        $this->app['auth']->forgetGuards();
        $this->withToken($phoneToken)->getJson(self::PROFILE)
            ->assertJsonPath('data.profile_version', 3)->assertJsonPath('data.visible_to_banks', false);
    }

    public function test_profile_validation_preserves_legacy_locations_and_calculates_ninety_days_in_gaza(): void
    {
        // November 22 in Gaza while the UTC date is still November 21.
        $this->travelTo(CarbonImmutable::parse('2026-11-21 22:30:00', 'UTC'));
        $donor = User::factory()->create();
        $profile = DonorProfile::factory()->for($donor)->create(['city' => 'Legacy location']);
        $other = User::factory()->create(['phone' => '0591212121']);
        Sanctum::actingAs($donor);

        $this->getJson('/api/v1/lookups/locations')->assertOk()->assertJsonFragment(['city' => 'غزة']);
        $this->getJson(self::PROFILE)->assertJsonPath('data.location_supported', false)
            ->assertJsonPath('data.waiting.remaining_days', null);
        $this->patchJson(self::PROFILE, [
            'profile_version' => 1, 'city' => 'غزة', 'area' => 'تل السلطان',
        ])->assertUnprocessable()->assertJsonValidationErrors('area');
        $this->patchJson(self::PROFILE, [
            'profile_version' => 1, 'phone' => $other->phone, 'last_donation_date' => '2026-11-23',
        ])->assertUnprocessable()->assertJsonValidationErrors(['phone', 'last_donation_date']);
        $this->patchJson(self::PROFILE, [
            'profile_version' => 1, 'last_donation_date' => '2016-11-21',
        ])->assertUnprocessable()->assertJsonValidationErrors('last_donation_date');
        $profile->forceFill(['last_donation_date' => '2026-11-22', 'donation_history_verified_at' => now()])->save();
        $this->patchJson(self::PROFILE, [
            'profile_version' => 1, 'city' => 'غزة', 'area' => 'النصر',
            'phone' => '٠٥٩٧٦٥٤٣٢١', 'blood_type' => 'A+',
        ])->assertOk()->assertJsonPath('data.phone', '0597654321')
            ->assertJsonPath('data.location_supported', true)
            ->assertJsonPath('data.blood_type_source', 'self_reported')
            ->assertJsonPath('data.waiting.next_allowed_date', '2027-02-20')
            ->assertJsonPath('data.waiting.remaining_days', 90);

        $this->travelTo(CarbonImmutable::parse('2027-02-20', 'Asia/Gaza'));
        $this->getJson(self::PROFILE)->assertJsonPath('data.waiting.remaining_days', 0)
            ->assertJsonPath('data.waiting.is_blocked', false);
        $this->patchJson(self::PROFILE, ['profile_version' => 2, 'blood_type' => null])
            ->assertOk()->assertJsonPath('data.last_donation_date', '2026-11-22')
            ->assertJsonPath('data.blood_type_source', 'unknown');
    }

    public function test_verified_blood_type_is_locked_and_its_bank_is_visible_to_admin(): void
    {
        $donor = User::factory()->create();
        $bank = BloodBank::create(['name' => 'بنك الفحص', 'email' => 'bank@example.com', 'phone' => '123', 'region' => 'غزة']);
        DonorProfile::factory()->for($donor)->create([
            'blood_type' => 'O+',
            'blood_type_status' => BloodTypeStatus::Verified,
            'blood_type_verified_by_blood_bank_id' => $bank->id,
        ]);

        Sanctum::actingAs($donor);
        $this->getJson(self::PROFILE)->assertJsonPath('data.blood_type_locked', true)
            ->assertJsonPath('data.blood_type_verified_by.name', $bank->name);
        $this->patchJson(self::PROFILE, ['profile_version' => 1, 'blood_type' => null, 'name' => 'اسم جديد'])
            ->assertUnprocessable()->assertJsonPath('code', 'BLOOD_TYPE_LOCKED');
        $this->assertDatabaseHas('audit_logs', ['user_id' => $donor->id, 'action' => 'DONOR_BLOOD_TYPE_CHANGE_REJECTED']);

        Sanctum::actingAs(User::factory()->systemAdmin()->create());
        $this->getJson('/api/v1/admin/users')->assertOk()
            ->assertJsonPath('data.data.0.donor_profile.blood_type_verified_by_bank.name', $bank->name);
    }

    public function test_donor_routes_require_authentication_and_an_active_donor_role(): void
    {
        $this->getJson(self::PROFILE)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->systemAdmin()->create());
        $this->getJson(self::PROFILE)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        Sanctum::actingAs(User::factory()->create(['status' => UserStatus::Suspended]));
        $this->getJson(self::PROFILE)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }
}

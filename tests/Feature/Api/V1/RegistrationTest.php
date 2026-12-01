<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_donor_can_register_and_sensitive_identity_is_not_stored_as_plain_text(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('data.email', 'do***@gmail.com')
            ->assertJsonStructure(['data' => ['challenge_id', 'email', 'expires_in_seconds']]);

        $user = User::query()->where('email', 'donor@gmail.com')->firstOrFail();

        $this->assertSame(UserRole::Donor, $user->role);
        $this->assertSame(UserStatus::PendingVerification, $user->status);
        $this->assertNull($user->email_verified_at);
        $this->assertSame('123456789', $user->national_id);
        $this->assertNotSame('123456789', DB::table('users')->where('id', $user->id)->value('national_id'));
        $this->assertDatabaseHas('donor_profiles', [
            'user_id' => $user->id,
            'blood_type' => 'O+',
            'city' => 'غزة',
        ]);
        $this->assertDatabaseHas('email_verification_codes', ['user_id' => $user->id]);

        Notification::assertSentTo($user, EmailVerificationCodeNotification::class);
    }

    public function test_registration_from_the_frontend_origin_does_not_require_a_csrf_token(): void
    {
        Notification::fake();

        $response = $this->withHeader('Origin', 'http://localhost:3000')
            ->postJson('/api/v1/auth/register', $this->payload());

        $response->assertCreated();
    }

    public function test_arabic_digits_are_normalized_before_validation_and_storage(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => 'arabic-digits@gmail.com',
            'phone' => '٠٥٩١٢٣٤٥٦٧',
            'national_id' => '١٢٣٤٥٦٧٨٩',
        ]));

        $response->assertCreated();
        $this->assertDatabaseHas('users', [
            'email' => 'arabic-digits@gmail.com',
            'phone' => '0591234567',
        ]);
    }

    public function test_email_phone_and_national_id_must_each_be_unique(): void
    {
        Notification::fake();

        $this->postJson('/api/v1/auth/register', $this->payload())->assertCreated();

        $this->postJson('/api/v1/auth/register', $this->payload([
            'phone' => '0591234568',
            'national_id' => '123456788',
        ]))->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => 'other-phone@gmail.com',
            'national_id' => '123456787',
        ]))->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => 'other-id@gmail.com',
            'phone' => '0591234569',
        ]))->assertUnprocessable()->assertJsonValidationErrors('national_id');
    }

    public function test_phone_identity_and_email_formats_are_rejected_when_invalid(): void
    {
        $response = $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => 'not-an-email',
            'phone' => '0561234567',
            'national_id' => '12345678',
        ]));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone', 'national_id']);
    }

    public function test_registration_rejects_an_area_from_another_city(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'city' => 'غزة', 'area' => 'جباليا',
        ])->assertUnprocessable()->assertJsonValidationErrors('area')->assertJsonMissingValidationErrors('city');
    }

    public function test_registration_rejects_an_email_domain_without_dns_records_when_enabled(): void
    {
        config()->set('hayat.registration.require_email_dns', true);

        $response = $this->postJson('/api/v1/auth/register', $this->payload([
            'email' => 'donor@domain.invalid',
        ]));

        $response->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'name' => 'Donor User',
            'email' => 'donor@gmail.com',
            'phone' => '0591234567',
            'national_id' => '123456789',
            'password' => 'Password1',
            'password_confirmation' => 'Password1',
            'blood_type' => 'O+',
            'city' => 'غزة',
            'area' => 'الرمال',
            'last_donation_date' => '2026-01-01',
        ], $overrides);
    }
}

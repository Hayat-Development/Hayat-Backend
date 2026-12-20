<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserStatus;
use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_code_verifies_and_activates_the_account(): void
    {
        [$user, $challenge, $code] = $this->registeredChallenge();

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $challenge->id,
            'code' => $code,
        ])->assertOk()->assertJsonPath('data.email_verified_at', fn ($value) => is_string($value));

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotNull($challenge->refresh()->consumed_at);
        $this->postJson('/api/v1/auth/email/verify', ['challenge_id' => $challenge->id, 'code' => $code])->assertOk();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/donor/notifications')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'account_activated')->assertJsonPath('data.0.request_id', null);
    }

    public function test_wrong_or_expired_codes_are_rejected(): void
    {
        [, $challenge] = $this->registeredChallenge();

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $challenge->id,
            'code' => '999999',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');

        $this->assertSame(1, $challenge->refresh()->attempts);
        $challenge->update(['expires_at' => now()->subSecond()]);

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $challenge->id,
            'code' => '123456',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_resending_replaces_the_old_code(): void
    {
        [$user, $challenge, $oldCode] = $this->registeredChallenge();
        $challenge->update(['last_sent_at' => now()->subMinutes(2)]);

        $this->postJson('/api/v1/auth/email/resend', [
            'challenge_id' => $challenge->id,
        ])->assertAccepted()->assertJsonPath('data.challenge_id', $challenge->id);

        $notifications = Notification::sent($user, EmailVerificationCodeNotification::class);
        $this->assertCount(2, $notifications);
        $newCode = $notifications->last()->code;

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $challenge->id,
            'code' => $oldCode,
        ])->assertUnprocessable();

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $challenge->id,
            'code' => $newCode,
        ])->assertOk();
    }

    public function test_unverified_user_can_correct_email_and_receive_a_new_challenge(): void
    {
        [$user, $challenge] = $this->registeredChallenge();

        $response = $this->patchJson('/api/v1/auth/email', [
            'challenge_id' => $challenge->id,
            'email' => 'corrected@gmail.com',
        ])->assertOk()
            ->assertJsonPath('data.email', 'co*******@gmail.com');

        $user->refresh();
        $this->assertSame('corrected@gmail.com', $user->email);
        $this->assertDatabaseMissing('email_verification_codes', ['id' => $challenge->id]);

        $newChallenge = EmailVerificationCode::query()->findOrFail($response->json('data.challenge_id'));
        $code = Notification::sent($user, EmailVerificationCodeNotification::class)->last()->code;

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $newChallenge->id,
            'code' => $code,
        ])->assertOk();
    }

    public function test_fixed_verification_code_can_be_enabled_for_testing(): void
    {
        config()->set('hayat.email_verification.fixed_code', '111111');

        [, $challenge] = $this->registeredChallenge();

        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $challenge->id,
            'code' => '111111',
        ])->assertOk();
    }

    public function test_demo_registration_correction_and_resend_use_the_same_test_code(): void
    {
        $this->app['env'] = 'demo';
        config()->set('hayat.email_verification.fixed_code', null);
        [$user, $challenge, $code] = $this->registeredChallenge();
        $this->assertSame('111111', $code);

        $newId = $this->patchJson('/api/v1/auth/email', [
            'challenge_id' => $challenge->id,
            'email' => 'corrected@gmail.com',
        ])->assertOk()->json('data.challenge_id');
        $this->assertSame('111111', Notification::sent($user, EmailVerificationCodeNotification::class)->last()->code);

        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/email/resend', ['challenge_id' => $newId])->assertAccepted();
        $this->postJson('/api/v1/auth/email/verify', ['challenge_id' => $newId, 'code' => '111111'])->assertOk();
    }

    /** @return array{User, EmailVerificationCode, string} */
    private function registeredChallenge(): array
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Verification User',
            'email' => 'verify@gmail.com',
            'phone' => '0592222222',
            'national_id' => '222222222',
            'password' => 'Password1',
            'password_confirmation' => 'Password1',
            'city' => 'غزة',
            'area' => 'الرمال',
        ])->assertCreated();

        $user = User::query()->where('email', 'verify@gmail.com')->firstOrFail();
        $challenge = EmailVerificationCode::query()->findOrFail($response->json('data.challenge_id'));
        $code = Notification::sent($user, EmailVerificationCodeNotification::class)->first()->code;

        return [$user, $challenge, $code];
    }
}

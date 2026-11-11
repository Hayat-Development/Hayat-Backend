<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserStatus;
use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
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

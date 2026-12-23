<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_is_generic_and_sends_mail_only_for_an_existing_user(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset@gmail.com']);

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'RESET@GMAIL.COM',
        ])->assertAccepted();

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => 'missing@gmail.com',
        ])->assertAccepted();

        Notification::assertSentToTimes($user, ResetPasswordNotification::class, 1);
    }

    public function test_valid_reset_changes_password_and_revokes_existing_tokens(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'reset-valid@gmail.com']);
        $user->createToken('old-browser');

        $this->postJson('/api/v1/auth/forgot-password', [
            'email' => $user->email,
        ])->assertAccepted();

        $token = Notification::sent($user, ResetPasswordNotification::class)->first()->token;

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'NewPassword2',
            'password_confirmation' => 'NewPassword2',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('NewPassword2', $user->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_invalid_reset_token_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'reset-invalid@gmail.com']);

        $this->postJson('/api/v1/auth/reset-password', [
            'email' => $user->email,
            'token' => 'invalid-token',
            'password' => 'NewPassword2',
            'password_confirmation' => 'NewPassword2',
        ])->assertUnprocessable()->assertJsonValidationErrors('token');
    }
}

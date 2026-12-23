<?php

namespace Tests\Feature\Api\V1;

use App\Models\DonorProfile;
use App\Models\User;
use App\Notifications\DonorEmailChangeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonorEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = '/api/v1/donor/profile/email';

    public function test_verified_change_switches_login_email_and_invalidates_an_older_profile_version(): void
    {
        config()->set('hayat.email_verification.fixed_code', '111111');
        Notification::fake();
        $donor = User::factory()->create();
        DonorProfile::factory()->for($donor)->create();
        Sanctum::actingAs($donor);
        $oldEmail = $donor->email;
        $newEmail = 'new@example.com';

        $this->postJson(self::EMAIL.'/change', ['email' => $newEmail, 'current_password' => 'Password1'])
            ->assertAccepted()->assertJsonPath('data.email', $oldEmail)->assertJsonPath('data.pending_email', $newEmail)
            ->assertJsonPath('data.profile_version', 2);
        $this->postJson('/api/v1/auth/login', ['login' => $oldEmail, 'password' => 'Password1'])->assertOk();
        Notification::assertSentOnDemand(DonorEmailChangeNotification::class,
            fn ($notification, $channels, $recipient) => $recipient->routeNotificationFor('mail') === $oldEmail
                && $notification->code === null);
        $code = $this->sentCode();
        $this->assertSame('111111', $code);

        $this->postJson(self::EMAIL.'/verify', ['code' => $code])->assertOk()
            ->assertJsonPath('data.email', $newEmail)->assertJsonPath('data.pending_email', null)
            ->assertJsonPath('data.profile_version', 3);
        $this->postJson(self::EMAIL.'/verify', ['code' => $code])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['login' => $newEmail, 'password' => 'Password1'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['login' => $oldEmail, 'password' => 'Password1'])->assertUnauthorized();
        $this->patchJson('/api/v1/donor/profile', ['profile_version' => 2, 'name' => 'Stale'])
            ->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['user_id' => $donor->id, 'action' => 'DONOR_EMAIL_CHANGED']);
    }

    public function test_email_change_enforces_limits_expiry_and_cancellation(): void
    {
        $this->app['env'] = 'demo';
        config()->set('hayat.email_verification.fixed_code', null);
        Notification::fake();
        $donor = User::factory()->create();
        DonorProfile::factory()->for($donor)->create();
        Sanctum::actingAs($donor);

        $this->postJson(self::EMAIL.'/change', ['email' => 'new@example.com', 'current_password' => 'Password1'])
            ->assertAccepted();
        $this->postJson(self::EMAIL.'/resend')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame('111111', $this->sentCode());
        $wrong = $this->sentCode() === '000000' ? '000001' : '000000';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::EMAIL.'/verify', ['code' => $wrong])->assertUnprocessable();
        }
        $this->postJson(self::EMAIL.'/verify', ['code' => $this->sentCode()])
            ->assertTooManyRequests()->assertHeader('Retry-After');

        $this->travel(61)->seconds();
        $this->postJson(self::EMAIL.'/resend')->assertAccepted()->assertJsonPath('data.pending_email', 'new@example.com');
        $code = $this->sentCode();
        $this->assertSame('111111', $code);
        $this->travel(11)->minutes();
        $this->postJson(self::EMAIL.'/verify', ['code' => $code])->assertUnprocessable();
        $this->deleteJson(self::EMAIL.'/change')->assertOk()->assertJsonPath('data.email', $donor->email);
        $this->assertDatabaseMissing('donor_email_changes', ['user_id' => $donor->id]);
    }

    private function sentCode(): string
    {
        return Notification::sent(new AnonymousNotifiable, DonorEmailChangeNotification::class,
            fn (DonorEmailChangeNotification $notification) => $notification->code !== null)->last()->code;
    }
}

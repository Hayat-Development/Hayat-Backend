<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserStatus;
use App\Models\DonorProfile;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_login_by_email_or_phone(): void
    {
        $user = User::factory()->create([
            'email' => 'login@gmail.com',
            'phone' => '0593333333',
        ]);
        DonorProfile::factory()->for($user)->create();

        $emailResponse = $this->postJson('/api/v1/auth/login', [
            'login' => 'LOGIN@GMAIL.COM',
            'password' => 'Password1',
            'device_name' => 'react-web',
        ])->assertOk()
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonPath('data.user.role', 'donor')
            ->assertJsonPath('data.user.dashboard_key', 'donor');

        $this->postJson('/api/v1/auth/login', [
            'login' => '٠٥٩٣٣٣٣٣٣٣',
            'password' => 'Password1',
        ])->assertOk();

        $this->assertNotNull($user->refresh()->last_login_at);
        $this->assertNotEmpty($emailResponse->json('data.token'));
    }

    public function test_token_can_access_me_and_logout_revokes_only_that_token(): void
    {
        $user = User::factory()->create();
        DonorProfile::factory()->for($user)->create();
        $token = $user->createToken('browser')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.id', $user->id)
            ->assertJsonPath('data.user.national_id_masked', fn ($value) => str_ends_with($value, substr($user->national_id, -4)));

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);

        // Each production HTTP request has a fresh guard instance.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    }

    public function test_unverified_suspended_and_inactive_organization_accounts_cannot_login(): void
    {
        Notification::fake();

        $unverified = User::factory()->unverified()->create(['email' => 'unverified@gmail.com']);
        $this->postJson('/api/v1/auth/login', [
            'login' => $unverified->email,
            'password' => 'Password1',
        ])->assertForbidden()->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
        Notification::assertSentTo($unverified, EmailVerificationCodeNotification::class);

        $suspended = User::factory()->suspended()->create(['email' => 'suspended@gmail.com']);
        $this->postJson('/api/v1/auth/login', [
            'login' => $suspended->email,
            'password' => 'Password1',
        ])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_SUSPENDED');

        $representative = User::factory()->organizationRepresentative()->create([
            'email' => 'representative@gmail.com',
        ]);
        $organization = Organization::factory()->suspended()->create([
            'primary_representative_id' => $representative->id,
        ]);
        OrganizationMembership::factory()->for($organization)->for($representative)->create();

        $this->postJson('/api/v1/auth/login', [
            'login' => $representative->email,
            'password' => 'Password1',
        ])->assertForbidden()->assertJsonPath('code', 'ORGANIZATION_SUSPENDED');
    }

    public function test_a_token_stops_working_immediately_when_account_is_suspended(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('browser')->plainTextToken;
        $user->update(['status' => UserStatus::Suspended]);

        $this->withToken($token)->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'ACCOUNT_INACTIVE');
    }

    public function test_login_is_rate_limited_after_five_attempts_per_minute(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/v1/auth/login', [
                'login' => 'rate-limit@gmail.com',
                'password' => 'WrongPassword1',
            ])->assertUnauthorized();
        }

        $this->postJson('/api/v1/auth/login', [
            'login' => 'rate-limit@gmail.com',
            'password' => 'WrongPassword1',
        ])->assertTooManyRequests()->assertJsonPath('code', 'RATE_LIMITED');
    }
}

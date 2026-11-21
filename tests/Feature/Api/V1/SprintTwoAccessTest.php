<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\BloodBank;
use App\Models\User;
use App\Notifications\EmailVerificationCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SprintTwoAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_can_create_a_bank_and_its_representative(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $payload = [
            'name' => 'Central Blood Bank',
            'region' => 'Gaza', 'address' => 'Main Street',
            'representative' => [
                'name' => 'Bank Representative', 'email' => 'rep@example.com', 'phone' => '0591111111',
                'national_id' => '123456789', 'password' => 'Password1',
                'password_confirmation' => 'Password1',
            ],
        ];

        $this->withToken($admin->createToken('test')->plainTextToken)
            ->postJson('/api/v1/banks', $payload)->assertCreated()
            ->assertJsonPath('data.representative.role', UserRole::BloodBankRep->value);

        $this->assertDatabaseHas('blood_banks', ['email' => 'rep@example.com', 'phone' => '0591111111']);
        $this->assertDatabaseHas('users', ['email' => 'rep@example.com', 'blood_bank_id' => 1]);

        $donor = User::factory()->create();
        $this->app['auth']->forgetGuards();
        $payload['representative']['email'] = 'second-rep@example.com';
        $this->withToken($donor->createToken('test')->plainTextToken)
            ->postJson('/api/v1/banks', $payload)->assertForbidden();
    }

    public function test_representative_can_only_manage_staff_in_own_bank(): void
    {
        $firstBank = BloodBank::create(['name' => 'First', 'email' => 'first@example.com', 'phone' => '111', 'region' => 'Gaza']);
        $secondBank = BloodBank::create(['name' => 'Second', 'email' => 'second@example.com', 'phone' => '222', 'region' => 'Rafah']);
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $firstBank->id]);
        $otherStaff = User::factory()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $secondBank->id]);
        $token = $rep->createToken('test')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/org/staff', [
            'name' => 'New Staff', 'email' => 'staff@example.com', 'phone' => '0592222222',
            'national_id' => '987654321', 'blood_bank_id' => $secondBank->id,
            'password' => 'Password1', 'password_confirmation' => 'Password1',
        ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'staff@example.com', 'blood_bank_id' => $firstBank->id]);
        $this->withToken($token)->patchJson('/api/v1/org/staff/'.$otherStaff->id.'/status', [
            'status' => 'suspended',
            'reason' => 'User policy violation',
        ])->assertNotFound();

        $ordinaryStaff = User::factory()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $firstBank->id]);
        $this->app['auth']->forgetGuards();
        $this->withToken($ordinaryStaff->createToken('test')->plainTextToken)
            ->getJson('/api/v1/org/staff')->assertForbidden();
    }

    public function test_new_staff_can_verify_then_login_and_suspension_revokes_access(): void
    {
        Notification::fake();
        $bank = BloodBank::create(['name' => 'First', 'email' => 'first@example.com', 'phone' => '111', 'region' => 'Gaza']);
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
        $repToken = $rep->createToken('test')->plainTextToken;

        $response = $this->withToken($repToken)->postJson('/api/v1/org/staff', [
            'name' => 'New Staff', 'email' => 'new.staff@example.com', 'phone' => '0593333333',
            'national_id' => '111222333', 'password' => 'Password1',
            'password_confirmation' => 'Password1',
        ])->assertCreated();
        $staff = User::findOrFail($response->json('data.id'));

        $this->app['auth']->forgetGuards();
        $login = $this->postJson('/api/v1/auth/login', [
            'login' => $staff->email, 'password' => 'Password1', 'device_name' => 'test',
        ])->assertForbidden()->assertJsonPath('code', 'EMAIL_NOT_VERIFIED');
        $challengeId = $login->json('data.challenge_id');
        $code = Notification::sent($staff, EmailVerificationCodeNotification::class)->first()->code;

        $this->postJson('/api/v1/auth/email/verify', ['challenge_id' => $challengeId, 'code' => $code])->assertOk();
        $login = $this->postJson('/api/v1/auth/login', [
            'login' => $staff->email, 'password' => 'Password1', 'device_name' => 'test',
        ])->assertOk()->assertJsonPath('data.user.role', UserRole::BankStaff->value);
        $staffToken = $login->json('data.token');

        $this->app['auth']->forgetGuards();
        $this->withToken($repToken)->patchJson('/api/v1/org/staff/'.$staff->id.'/status', [
            'status' => 'suspended',
            'reason' => 'Repeated policy violation',
        ])->assertOk();
        $this->assertSame('Repeated policy violation', $staff->fresh()->suspension_reason);
        $this->assertDatabaseMissing('personal_access_tokens', ['token' => hash('sha256', explode('|', $staffToken, 2)[1])]);

        $this->app['auth']->forgetGuards();
        $this->withToken($staffToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspending_bank_revokes_its_users_and_blocks_login(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $bank = BloodBank::create(['name' => 'First', 'email' => 'first@example.com', 'phone' => '111', 'region' => 'Gaza']);
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
        $repToken = $rep->createToken('test')->plainTextToken;

        $this->withToken($admin->createToken('test')->plainTextToken)
            ->patchJson('/api/v1/banks/'.$bank->id.'/status', [
                'status' => 'suspended',
                'reason' => 'License expired',
            ])->assertOk();
        $this->assertSame('License expired', $bank->fresh()->suspension_reason);
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/login', [
            'login' => $rep->email, 'password' => 'Password1', 'device_name' => 'test',
        ])->assertForbidden()->assertJsonPath('code', 'ORGANIZATION_SUSPENDED');

        $this->app['auth']->forgetGuards();
        $this->withToken($repToken)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspension_requires_a_reason(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $bank = BloodBank::create(['name' => 'First', 'email' => 'first@example.com', 'phone' => '111', 'region' => 'Gaza']);

        $this->withToken($admin->createToken('test')->plainTextToken)
            ->patchJson('/api/v1/banks/'.$bank->id.'/status', ['status' => 'suspended'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    public function test_admin_can_suspend_a_user_only_with_a_reason(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $user = User::factory()->create();
        $token = $admin->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/users')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $user->id);

        $this->withToken($token)->patchJson('/api/v1/admin/users/'.$user->id.'/status', [
            'status' => 'suspended',
        ])->assertUnprocessable()->assertJsonValidationErrors('reason');

        $this->withToken($token)->patchJson('/api/v1/admin/users/'.$user->id.'/status', [
            'status' => 'suspended',
            'reason' => 'Repeated misuse of the platform',
        ])->assertOk();

        $this->assertSame(UserStatus::Suspended, $user->fresh()->status);
        $this->assertSame('Repeated misuse of the platform', $user->fresh()->suspension_reason);
    }

    public function test_duplicate_staff_contact_and_identity_errors_are_returned_clearly(): void
    {
        $bank = BloodBank::create(['name' => 'First', 'email' => 'first@example.com', 'phone' => '111', 'region' => 'Gaza']);
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
        $existing = User::factory()->create();

        $response = $this->withToken($rep->createToken('test')->plainTextToken)
            ->postJson('/api/v1/org/staff', [
                'name' => 'Duplicate User',
                'email' => $existing->email,
                'phone' => $existing->phone,
                'national_id' => $existing->national_id,
                'password' => 'Password1',
                'password_confirmation' => 'Password1',
            ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'phone', 'national_id']);

        $this->assertSame('البريد الإلكتروني مستخدم مسبقاً.', $response->json('errors.email.0'));
        $this->assertSame('رقم الجوال مستخدم مسبقاً.', $response->json('errors.phone.0'));
        $this->assertSame('رقم الهوية مستخدم مسبقًا.', $response->json('errors.national_id.0'));
    }
}

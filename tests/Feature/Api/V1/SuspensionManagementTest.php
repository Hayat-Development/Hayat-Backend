<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Models\BloodBank;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SuspensionManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_reactivate_or_permanently_delete_a_suspended_bank_only(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $bank = $this->bank('local');
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
        $repToken = $rep->createToken('old')->plainTextToken;
        $adminToken = $admin->createToken('admin')->plainTextToken;
        $statusPath = "/api/v1/banks/{$bank->id}/status";
        $deletePath = "/api/v1/banks/{$bank->id}/permanent";

        $this->withToken($adminToken)->deleteJson($deletePath)->assertConflict();
        $this->patchJson($statusPath, ['status' => 'suspended', 'reason' => 'Review required'])->assertOk();
        $this->getJson('/api/v1/banks?suspended=0')->assertJsonCount(0, 'data.data');
        $this->getJson('/api/v1/banks?suspended=1')
            ->assertJsonPath('data.data.0.id', $bank->id)
            ->assertJsonPath('data.data.0.suspension_reason', 'Review required');

        $this->app['auth']->forgetGuards();
        $this->withToken($repToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->patchJson($statusPath, ['status' => 'active'])->assertOk();
        $this->getJson('/api/v1/banks?suspended=1')->assertJsonCount(0, 'data.data');
        $this->getJson('/api/v1/banks?suspended=0')->assertJsonPath('data.data.0.id', $bank->id);
        $this->patchJson($statusPath, ['status' => 'suspended', 'reason' => 'Closing'])->assertOk();

        $this->deleteJson($deletePath)->assertOk();
        $this->assertDatabaseMissing('blood_banks', ['id' => $bank->id]);
        $this->assertDatabaseMissing('users', ['id' => $rep->id]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'DELETE_BLOOD_BANK']);

        \Illuminate\Support\Facades\Notification::fake();
        $registration = [
            'name' => 'New donor', 'email' => $rep->email, 'phone' => $rep->phone,
            'national_id' => $rep->national_id, 'city' => 'غزة', 'area' => 'الرمال',
            'password' => 'Password1', 'password_confirmation' => 'Password1',
        ];
        $this->postJson('/api/v1/auth/register', $registration)->assertCreated();
    }

    public function test_representative_can_act_only_on_suspended_staff_in_their_own_bank(): void
    {
        $bank = $this->bank('local');
        $other = $this->bank('other');
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
        $own = User::factory()->suspended()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $bank->id]);
        $external = User::factory()->suspended()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $other->id]);
        $donor = User::factory()->suspended()->create(['blood_bank_id' => $bank->id]);
        $admin = User::factory()->systemAdmin()->create();

        $this->withToken($rep->createToken('rep')->plainTextToken)->getJson('/api/v1/org/staff?suspended=1')
            ->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $own->id);
        $this->getJson('/api/v1/admin/users?suspended=1')->assertForbidden();
        $this->deleteJson("/api/v1/banks/{$other->id}/permanent")->assertForbidden();
        foreach ([$external, $donor, $rep] as $outsideScope) {
            $this->deleteJson("/api/v1/org/staff/{$outsideScope->id}/permanent")->assertNotFound();
            $this->patchJson("/api/v1/org/staff/{$outsideScope->id}/status", ['status' => 'active'])->assertNotFound();
        }

        $this->patchJson("/api/v1/org/staff/{$own->id}/status", ['status' => 'active'])->assertOk();
        $this->deleteJson("/api/v1/org/staff/{$own->id}/permanent")->assertConflict();
        $this->patchJson("/api/v1/org/staff/{$own->id}/status", ['status' => 'suspended', 'reason' => 'Employment ended'])->assertOk();
        $this->deleteJson("/api/v1/org/staff/{$own->id}/permanent")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $own->id]);

        $this->app['auth']->forgetGuards();
        $this->withToken($admin->createToken('admin')->plainTextToken)
            ->getJson('/api/v1/admin/users?suspended=1')
            ->assertOk()->assertJsonCount(2, 'data.data')->assertJsonFragment(['email' => $donor->email])
            ->assertJsonFragment(['email' => $external->email]);
        $this->deleteJson("/api/v1/admin/users/{$admin->id}/permanent")->assertNotFound();
        $this->deleteJson("/api/v1/admin/users/{$donor->id}/permanent")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $donor->id]);
    }

    public function test_reactivation_does_not_skip_email_verification_and_legacy_archives_can_return(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $user = User::factory()->unverified()->create();
        $issue = app(EmailVerificationService::class)->issue($user);
        $statusPath = "/api/v1/admin/users/{$user->id}/status";

        $this->withToken($admin->createToken('admin')->plainTextToken)
            ->patchJson($statusPath, ['status' => 'suspended', 'reason' => 'Manual review'])->assertOk();
        $this->postJson('/api/v1/auth/email/verify', [
            'challenge_id' => $issue['challenge']->id, 'code' => $issue['code'],
        ])->assertForbidden();
        $this->patchJson($statusPath, ['status' => 'active'])->assertJsonPath('data.status', 'pending_verification');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'email_verified_at' => null]);

        $user->delete();
        $this->getJson('/api/v1/admin/users?suspended=1')->assertJsonPath('data.data.0.id', $user->id);
        $this->patchJson($statusPath, ['status' => 'active'])->assertOk();
        $this->assertNotSoftDeleted($user);
    }

    public function test_bank_deletion_preserves_donation_history_and_removes_it_from_new_choices(): void
    {
        $admin = User::factory()->systemAdmin()->create();
        $bank = $this->bank('local');
        $rep = User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
        $staff = User::factory()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $bank->id]);
        $staff->delete();
        $donation = DB::table('donation_requests')->insertGetId([
            'blood_bank_id' => $rep->id, 'institution_id' => $bank->id, 'blood_type' => 'O+',
            'quantity' => 2, 'status' => 'fulfilled',
        ]);
        DB::table('donation_responses')->insert([
            'donation_request_id' => $donation, 'user_id' => $staff->id, 'status' => 'completed',
        ]);
        $this->getJson('/api/v1/lookups/blood-banks')->assertJsonPath('data.0.id', $bank->id);
        $bank->update(['status' => 'suspended']);
        DB::table('blood_inventories')->insert(['blood_bank_id' => $bank->id, 'blood_type' => 'O+', 'quantity' => 10]);

        $this->withToken($admin->createToken('admin')->plainTextToken)
            ->deleteJson("/api/v1/banks/{$bank->id}/permanent")->assertOk();
        $this->getJson('/api/v1/lookups/blood-banks')->assertJsonCount(0, 'data');
        $this->assertDatabaseMissing('blood_inventories', ['blood_bank_id' => $bank->id]);
        $this->assertDatabaseMissing('users', ['id' => $staff->id]);
        $this->assertDatabaseHas('donation_requests', [
            'id' => $donation, 'blood_bank_id' => null, 'institution_id' => null,
            'institution_name' => $bank->name, 'status' => 'fulfilled',
        ]);
        $this->assertDatabaseHas('donation_responses', [
            'donation_request_id' => $donation, 'user_id' => null, 'status' => 'completed',
        ]);
    }

    private function bank(string $name): BloodBank
    {
        return BloodBank::create([
            'name' => $name,
            'email' => $name.'@example.com',
            'phone' => $name === 'local' ? '0599872341' : '0599872342',
            'region' => 'Gaza',
        ]);
    }
}

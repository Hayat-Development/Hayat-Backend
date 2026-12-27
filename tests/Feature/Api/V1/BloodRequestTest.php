<?php

namespace Tests\Feature\Api\V1;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\BloodBank;
use App\Models\DonorProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BloodRequestTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/v1/bank/requests';

    public function test_bank_members_can_manage_only_their_own_requests(): void
    {
        $bank = $this->bank('main');
        $otherBank = $this->bank('other');
        $rep = $this->member($bank, UserRole::BloodBankRep);
        $staff = $this->member($bank, UserRole::BankStaff);
        $payload = ['blood_type' => 'A+', 'units' => 2, 'priority' => 'high', 'bank_id' => $otherBank->id];
        $this->getJson(self::PATH)->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson(self::PATH)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN_ROLE');
        $admin = User::factory()->systemAdmin()->create();
        Sanctum::actingAs($admin);
        $this->getJson(self::PATH)->assertForbidden();
        Sanctum::actingAs($rep);
        $this->postJson(self::PATH, $payload)->assertUnprocessable()->assertJsonPath('code', 'BANK_PROFILE_INCOMPLETE');
        Sanctum::actingAs($admin);
        $this->patchJson('/api/v1/banks/'.$bank->id.'/location', ['city' => 'غزة', 'area' => 'النصر'])
            ->assertOk()->assertJsonPath('data.area', 'النصر');
        Sanctum::actingAs($rep);
        $id = $this->postJson(self::PATH, $payload)->assertCreated()->assertJsonPath('data.bank.id', $bank->id)->json('data.id');
        $url = self::PATH.'/'.$id;
        Sanctum::actingAs($this->member($otherBank, UserRole::BankStaff));
        $this->getJson(self::PATH)->assertJsonCount(0, 'data');
        $this->getJson($url)->assertNotFound()->assertJsonPath('code', 'REQUEST_NOT_FOUND');
        $this->patchJson($url, [])->assertNotFound();
        $this->postJson($url.'/cancel', [])->assertNotFound();
        $this->getJson($url.'/candidates')->assertNotFound();
        Sanctum::actingAs($staff);
        $this->getJson(self::PATH)->assertJsonCount(1, 'data')->assertJsonPath('meta.per_page', 20);
        $this->patchJson($url, ['units' => 2, 'reason' => 'Test no change'])->assertUnprocessable();
        $this->patchJson($url, ['units' => 4, 'reason' => 'Need more units'])->assertOk()->assertJsonPath('data.units', 4);
        $this->postJson($url.'/cancel', ['reason' => 'Request no longer needed'])->assertOk()->assertJsonPath('data.can_edit', false);
        $this->getJson($url.'/candidates')->assertConflict();
        $this->assertDatabaseHas('audit_logs', ['action' => 'BLOOD_REQUEST_UPDATED', 'user_id' => $staff->id]);
        $bank->update(['status' => 'suspended']);
        $this->getJson(self::PATH)->assertForbidden()->assertJsonPath('code', 'BANK_SUSPENDED');
        Sanctum::actingAs($admin);
        $this->deleteJson('/api/v1/banks/'.$bank->id.'/permanent')->assertOk();
        $this->assertDatabaseHas('blood_requests', ['id' => $id, 'bank_id' => null, 'bank_name' => $bank->name]);
    }

    public function test_candidates_require_confirmed_history_and_wait_until_day_ninety(): void
    {
        $this->travelTo(now('Asia/Gaza')->setDate(2026, 11, 30)->setTime(10, 0));
        $bank = $this->bank('eligible');
        $bank->update(['city' => 'غزة', 'area' => 'النصر']);
        $staff = $this->member($bank, UserRole::BankStaff);
        $donor = User::factory()->create();
        $never = User::factory()->create();
        $unknown = User::factory()->create();
        foreach ([$donor, $never, $unknown] as $user) {
            DonorProfile::factory()->for($user)->create(['blood_type' => 'O-', 'is_available' => true, 'visible_to_banks' => true]);
        }
        $otherBank = $this->bank('other-city');
        $otherBank->update(['city' => 'دير البلح', 'area' => 'البلد']);
        $otherDonor = User::factory()->create();
        DonorProfile::factory()->for($otherDonor)->create(['city' => 'دير البلح', 'blood_type' => 'O-', 'visible_to_banks' => true]);
        Sanctum::actingAs($donor);
        $this->getJson('/api/v1/lookups/blood-banks')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $bank->id);
        Sanctum::actingAs($staff);
        $url = '/api/v1/bank/donors/'.$donor->id.'/donation-history';
        $this->getJson('/api/v1/bank/donors?phone='.$donor->phone)->assertOk()->assertJsonPath('data.history_status', 'unverified');
        $this->getJson('/api/v1/bank/donors?pending=1')->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.id', $unknown->id)->assertJsonMissing(['id' => $otherDonor->id]);
        $this->patchJson($url, ['blood_type' => 'O-'])->assertForbidden();
        $donor->update(['name' => 'Searchable donor']);
        $donor->donorProfile()->update(['area' => 'النصر']);
        $unknown->donorProfile()->update(['visible_to_banks' => false, 'area' => 'النصر']);
        foreach (['name' => 'Searchable', 'blood_type' => 'O-', 'phone' => $donor->phone, 'area' => 'النصر', 'all' => 'Searchable'] as $field => $term) {
            $this->getJson('/api/v1/bank/donors?'.http_build_query(['q' => $term, 'field' => $field]))->assertOk()
                ->assertJsonFragment(['id' => $donor->id])->assertJsonMissing(['id' => $unknown->id]);
        }
        $this->getJson('/api/v1/bank/donors?field=name&q=O-')->assertJsonCount(0, 'data');
        $unknown->donorProfile()->update(['visible_to_banks' => true]);
        $this->patchJson($url, ['history_status' => 'recorded', 'last_donation_date' => '2026-12-01'])->assertUnprocessable();
        $this->getJson($url)->assertOk()->assertJsonPath('data.history_status', 'unverified');
        $this->getJson('/api/v1/bank/donors/'.$otherDonor->id.'/donation-history')->assertNotFound();
        $this->patchJson($url, ['history_status' => 'never_donated'])->assertForbidden();
        Sanctum::actingAs($this->member($bank, UserRole::BloodBankRep));
        $this->patchJson($url, ['history_status' => 'recorded', 'last_donation_date' => '2026-09-02'])
            ->assertOk()->assertJsonPath('data.waiting.remaining_days', 1);
        $this->patchJson($url, ['history_status' => 'never_donated'])->assertConflict()->assertJsonPath('code', 'DONATION_HISTORY_LOCKED');
        $this->patchJson('/api/v1/bank/donors/'.$never->id.'/donation-history', ['history_status' => 'never_donated'])->assertOk();
        $id = $this->postJson(self::PATH, ['blood_type' => 'A+', 'units' => 1, 'priority' => 'normal'])->assertCreated()->json('data.id');
        $candidates = self::PATH.'/'.$id.'/candidates';
        $this->getJson($candidates)->assertJsonCount(0, 'data');
        Sanctum::actingAs($this->member($bank, UserRole::BloodBankRep));
        $this->patchJson($url, ['blood_type' => 'O-'])->assertOk()
            ->assertJsonPath('data.blood_type_verified', true)->assertJsonPath('data.last_donation_date', '2026-09-02');
        $this->patchJson($url, ['blood_type' => 'O-'])->assertOk();
        $this->assertDatabaseCount('blood_request_notices', 1);
        $this->assertDatabaseHas('blood_request_notices', [
            'type' => 'blood_type_verified', 'donor_id' => $donor->id, 'request_id' => null,
        ]);
        $this->patchJson('/api/v1/bank/donors/'.$unknown->id.'/donation-history', ['blood_type' => 'O-'])->assertOk()
            ->assertJsonPath('data.history_status', 'unverified');
        $this->getJson('/api/v1/bank/donors?pending=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $never->id);
        $this->patchJson('/api/v1/bank/donors/'.$never->id.'/donation-history', ['blood_type' => 'O-'])->assertOk();
        $this->getJson('/api/v1/bank/donors?pending=1')->assertJsonCount(0, 'data');
        Sanctum::actingAs($staff);
        $this->getJson($candidates)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $never->id);
        $this->travel(1)->day();
        $this->getJson($candidates)->assertJsonCount(2, 'data')->assertJsonFragment(['id' => $donor->id]);
        $this->getJson($candidates.'?blood_type=B%2B')->assertJsonCount(0, 'data');
        $staff->update(['status' => UserStatus::Suspended]);
        $this->getJson($candidates)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_SUSPENDED');
    }

    private function bank(string $name): BloodBank
    {
        return BloodBank::create([
            'name' => $name, 'email' => $name.'@example.test',
            'phone' => fake()->unique()->numerify('08#######'), 'region' => 'غزة', 'status' => 'active',
        ]);
    }

    private function member(BloodBank $bank, UserRole $role): User
    {
        return User::factory()->create(['role' => $role, 'blood_bank_id' => $bank->id]);
    }
}

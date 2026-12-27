<?php

namespace Tests\Feature\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Models\BloodBank;
use App\Models\DonorProfile;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BloodRequestCoordinationTest extends TestCase
{
    use RefreshDatabase;

    private const BANK = '/api/v1/bank';
    private const DONOR = '/api/v1/donor';

    public function test_invitation_responses_release_and_shared_inbox(): void
    {
        $rep = $this->rep('first', 'غزة');
        $other = $this->rep('other', 'غزة');
        $donor = $this->donor('غزة');
        $distant = $this->donor('رفح');
        Sanctum::actingAs($rep);
        $id = $this->publish();
        $bankPath = self::BANK."/requests/{$id}";
        $this->getJson($bankPath.'/candidates')->assertJsonPath('data.0.can_invite', true);
        $this->postJson($bankPath.'/invitations', ['donor_id' => $distant->id])->assertConflict();
        $invitation = $this->postJson($bankPath.'/invitations', ['donor_id' => $donor->id])->assertCreated()->json('data.id');
        $this->postJson($bankPath.'/invitations', ['donor_id' => $donor->id])->assertOk()->assertJsonPath('data.id', $invitation);
        $this->getJson($bankPath.'/candidates')->assertJsonPath('data.0.can_invite', false);
        $second = $this->publish();

        Sanctum::actingAs($distant);
        $this->getJson(self::DONOR.'/requests')->assertJsonCount(0, 'data');
        $this->getJson(self::DONOR."/requests/{$id}")->assertNotFound();
        $this->patchJson(self::DONOR."/notifications/{$invitation}/read")->assertNotFound();
        Sanctum::actingAs($donor);
        $donorPath = self::DONOR."/requests/{$id}";
        $this->getJson(self::DONOR.'/notifications')->assertJsonCount(3, 'data')->assertJsonPath('meta.unread_count', 3);
        $this->patchJson(self::DONOR."/notifications/{$invitation}/read")->assertOk()->assertJsonPath('data.unread_count', 2);
        $this->getJson($donorPath)->assertJsonPath('data.can_accept', true);
        $this->putJson($donorPath.'/response', ['status' => 'declined'])->assertOk();
        $this->getJson(self::DONOR.'/requests?sort=oldest')->assertJsonPath('data.0.my_response.status', 'declined');
        $this->putJson($donorPath.'/response', ['status' => 'accepted'])->assertOk()->assertJsonPath('data.is_active', true);
        $this->putJson($donorPath.'/response', ['status' => 'accepted'])->assertOk();
        $this->putJson(self::DONOR."/requests/{$second}/response", ['status' => 'accepted'])
            ->assertConflict()->assertJsonPath('code', 'ACTIVE_COMMITMENT');
        $this->getJson(self::DONOR.'/requests')->assertJsonCount(0, 'data');
        $this->getJson(self::DONOR.'/active-commitment')->assertJsonPath('data.id', $id);

        Sanctum::actingAs($other);
        $this->getJson($bankPath.'/responses')->assertNotFound();
        $this->getJson(self::BANK.'/notifications')->assertJsonCount(0, 'data');
        $staff = User::factory()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $rep->blood_bank_id]);
        Sanctum::actingAs($staff);
        $this->getJson($bankPath)->assertJsonPath('data.accepted_count', 1)->assertJsonPath('data.confirmed_donations', 0);
        $this->getJson(self::BANK.'/notifications')->assertJsonCount(2, 'data');
        $this->patchJson(self::BANK.'/notifications/read-all')->assertJsonPath('data.updated', 2);
        Sanctum::actingAs($rep);
        $this->getJson(self::BANK.'/notifications')->assertJsonPath('meta.unread_count', 0);

        Sanctum::actingAs($donor);
        $donor->donorProfile()->update(['is_available' => false]);
        $this->putJson($donorPath.'/response', ['status' => 'withdrawn'])->assertOk()->assertJsonPath('data.is_active', false);
        $this->getJson(self::DONOR.'/active-commitment')->assertJsonPath('data', null);
        $donor->donorProfile()->update(['is_available' => true]);
        $this->putJson($donorPath.'/response', ['status' => 'accepted'])->assertOk();
        Sanctum::actingAs($rep);
        $this->postJson($bankPath.'/cancel', ['reason' => 'No longer needed'])->assertOk()->assertJsonPath('data.accepted_count', 0);
        $this->getJson($bankPath.'/responses')->assertJsonPath('data.0.status', 'accepted')->assertJsonPath('data.0.is_active', false);
        Sanctum::actingAs($donor);
        $this->getJson($donorPath)->assertJsonPath('data.cancel_reason', 'No longer needed')->assertJsonPath('data.can_accept', false);
        $this->putJson($donorPath.'/response', ['status' => 'accepted'])->assertConflict()->assertJsonPath('code', 'REQUEST_CLOSED');
        $this->getJson(self::DONOR.'/notifications')->assertJsonFragment(['type' => 'request_cancelled']);
    }

    public function test_suspending_a_bank_releases_the_commitment_and_refresh_is_deduplicated(): void
    {
        $rep = $this->rep('first', 'غزة');
        $donor = $this->donor('غزة');
        $donor->donorProfile()->update(['notify_enabled' => false]);
        Sanctum::actingAs($rep);
        $id = $this->publish();
        Sanctum::actingAs($donor);
        $this->getJson(self::DONOR.'/notifications')->assertJsonCount(0, 'data');
        $this->getJson(self::DONOR.'/requests')->assertJsonCount(1, 'data');
        $this->patchJson(self::DONOR.'/preferences', ['profile_version' => 1, 'notify_enabled' => true])->assertOk();
        $this->getJson(self::DONOR.'/notifications')->assertJsonCount(1, 'data');
        $this->getJson(self::DONOR.'/notifications')->assertJsonCount(1, 'data');
        $this->putJson(self::DONOR."/requests/{$id}/response", ['status' => 'accepted'])->assertOk();
        Sanctum::actingAs(User::factory()->systemAdmin()->create());
        $this->patchJson("/api/v1/banks/{$rep->blood_bank_id}/status", ['status' => 'suspended', 'reason' => 'Temporary'])->assertOk();
        Sanctum::actingAs($donor);
        $this->getJson(self::DONOR.'/active-commitment')->assertJsonPath('data', null);
        $this->getJson(self::DONOR.'/notifications')->assertJsonFragment(['type' => 'bank_suspended']);
        $this->getJson(self::DONOR.'/requests')->assertJsonCount(0, 'data');
        Sanctum::actingAs(User::factory()->systemAdmin()->create());
        $this->deleteJson("/api/v1/banks/{$rep->blood_bank_id}/permanent")->assertOk();
        $this->assertDatabaseHas('blood_request_responses', ['request_id' => $id, 'status' => 'accepted', 'active_donor_id' => null]);
        Sanctum::actingAs($donor);
        $this->getJson(self::DONOR."/requests/{$id}")->assertOk()->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.bank.name', 'first');
    }

    public function test_database_rejects_two_active_commitments_for_the_same_donor(): void
    {
        $donor = $this->donor('غزة');
        Sanctum::actingAs($this->rep('first', 'غزة'));
        $first = $this->publish();
        Sanctum::actingAs($this->rep('second', 'غزة'));
        $second = $this->publish();
        Sanctum::actingAs($donor);
        $this->putJson(self::DONOR."/requests/{$first}/response", ['status' => 'accepted'])->assertOk();

        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('blood_request_responses')->insert([
            'request_id' => $second, 'donor_id' => $donor->id, 'active_donor_id' => $donor->id,
            'donor_name' => $donor->name, 'status' => 'accepted', 'responded_at' => now(),
        ]);
    }

    private function publish(): int
    {
        return $this->postJson(self::BANK.'/requests', ['blood_type' => 'O+', 'units' => 2, 'priority' => 'normal'])
            ->assertCreated()->json('data.id');
    }

    private function rep(string $name, string $city): User
    {
        $bank = BloodBank::create(['name' => $name, 'email' => "{$name}@example.test", 'phone' => fake()->unique()->numerify('08#######'),
            'region' => $city, 'city' => $city, 'area' => 'البلد', 'status' => 'active']);
        return User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
    }

    private function donor(string $city): User
    {
        $donor = User::factory()->create();
        DonorProfile::factory()->for($donor)->create([
            'blood_type' => 'O-', 'blood_type_status' => BloodTypeStatus::Verified, 'city' => $city,
            'donation_history_verified_at' => now(), 'notify_enabled' => true, 'visible_to_banks' => true, 'is_available' => true,
        ]);
        return $donor;
    }

    public function test_campaign_appointment_versions_and_withdrawal(): void
    {
        $rep = $this->rep('first', 'غزة');
        $donor = $this->donor('غزة');
        Sanctum::actingAs($rep);
        $id = $this->publish();
        Sanctum::actingAs($donor);
        $path = self::DONOR."/requests/$id";
        $response = $this->putJson("$path/response", ['status' => 'accepted'])->assertOk()->json('data.id');
        $schedule = self::BANK."/requests/$id/responses/$response/appointment";
        Sanctum::actingAs($rep);
        $proposal = ['expected_version' => 0, 'scheduled_at' => now()->addDays(1)->toISOString()];
        Sanctum::actingAs($this->rep('other', 'غزة'));
        $this->postJson($schedule, $proposal)->assertNotFound();
        Sanctum::actingAs($this->donor('غزة'));
        $this->putJson("$path/appointment/reply", ['status' => 'accepted', 'expected_version' => 1])->assertNotFound();
        Sanctum::actingAs($rep);
        $this->postJson($schedule, $proposal)->assertOk()->assertJsonPath('data.appointment_version', 1);
        $this->postJson($schedule, $proposal)->assertConflict()->assertJsonPath('code', 'STALE_APPOINTMENT');
        Sanctum::actingAs($donor);
        $this->getJson($path)->assertJsonPath('data.my_response.can_reply_appointment', true);
        $time = now()->addDays(2)->toISOString();
        $this->putJson("$path/appointment/reply", ['status' => 'change_requested', 'requested_at' => $time,
            'expected_version' => 1])->assertOk();
        Sanctum::actingAs($rep);
        $this->postJson($schedule, ['expected_version' => 2, 'scheduled_at' => $time])->assertOk();
        Sanctum::actingAs($donor);
        $this->putJson("$path/appointment/reply", ['status' => 'accepted', 'expected_version' => 3])->assertOk();
        $this->putJson("$path/response", ['status' => 'withdrawn'])->assertOk();
        $this->assertDatabaseHas('appointments', ['response_id' => $response, 'status' => 'cancelled', 'appointment_version' => 5]);
        $this->putJson("$path/appointment/reply", ['status' => 'accepted', 'expected_version' => 4])->assertConflict();
    }

    public function test_voluntary_and_campaign_commitments_exclude_each_other(): void
    {
        $rep = $this->rep('first', 'غزة');
        $donor = $this->donor('غزة');
        Sanctum::actingAs($rep);
        $id = $this->publish();
        Sanctum::actingAs($donor);
        $path = self::DONOR.'/voluntary-requests';
        $data = ['bank_id' => $rep->blood_bank_id, 'kind' => 'blood_type_check'];
        $request = $this->postJson($path, $data)->assertCreated()->json('data.id');
        $campaign = self::DONOR."/requests/$id/response";
        $this->putJson($campaign, ['status' => 'accepted'])->assertConflict()->assertJsonPath('code', 'ACTIVE_COMMITMENT');
        Sanctum::actingAs($rep);
        $this->getJson(self::BANK."/requests/$id/candidates")->assertJsonCount(0, 'data');
        $this->postJson(self::BANK."/voluntary-requests/$request/decline", ['reason' => 'No capacity', 'expected_version' => 1])->assertOk();
        Sanctum::actingAs($donor);
        $this->putJson($campaign, ['status' => 'accepted'])->assertOk();
        $this->postJson($path, $data)->assertConflict()->assertJsonPath('code', 'ACTIVE_COMMITMENT');
    }
}

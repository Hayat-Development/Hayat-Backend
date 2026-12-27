<?php

namespace Tests\Feature;

use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\BloodBank;
use App\Models\User;
use App\Models\VoluntaryRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Sprint6VoluntaryAndVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function createBank(): BloodBank
    {
        return BloodBank::create([
            'name' => 'بنك الدم المركزي',
            'email' => 'bank-'.uniqid().'@example.com',
            'phone' => '059'.random_int(1000000, 9999999),
            'city' => 'Gaza',
            'region' => 'Gaza Strip',
            'status' => 'active',
        ]);
    }

    private function createDonor(array $profileOverrides = []): User
    {
        $nationalId = '9'.random_int(10000000, 99999999);

        $donor = User::create([
            'name' => 'متبرع اختبار',
            'email' => 'donor-'.uniqid().'@example.com',
            'phone' => '059'.random_int(1000000, 9999999),
            'national_id' => $nationalId,
            'national_id_hash' => hash('sha256', $nationalId),
            'password' => bcrypt('password'),
            'role' => UserRole::Donor->value,
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);

        $donor->forceFill([
            'role' => UserRole::Donor->value,
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ])->save();

        $donor = $donor->fresh();

        if (method_exists($donor, 'donorProfile')) {
            $donor->donorProfile()->create(array_merge([
                'blood_type' => 'O+',
                'blood_type_status' => BloodTypeStatus::Verified->value,
                'donation_history_verified_at' => now()->subMonths(6),
                'last_donation_date' => now()->subDays(120)->toDateString(),
                'is_available' => true,
                'visible_to_banks' => true,
                'notify_enabled' => true,
                'city' => 'Gaza',
                'area' => 'Rimal',
                'profile_version' => 1,
            ], $profileOverrides));
        }

        return $donor;
    }

    protected function createRep(int $bankId): User
    {
        $rep = User::factory()->create([
            'role' => UserRole::BloodBankRep->value,
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ]);

        $attributes = [
            'role' => UserRole::BloodBankRep->value,
            'status' => UserStatus::Active->value,
            'email_verified_at' => now(),
        ];

        if (Schema::hasColumn('users', 'bank_id')) {
            $attributes['bank_id'] = $bankId;
        }

        if (Schema::hasColumn('users', 'blood_bank_id')) {
            $attributes['blood_bank_id'] = $bankId;
        }

        $rep->forceFill($attributes)->save();

        return $rep->fresh();
    }

    public function test_blocks_duplicate_active_voluntary_commitment_with_409(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor();
        Sanctum::actingAs($donor);

        $first = $this->postJson('/api/v1/donor/voluntary-requests', [
            'bank_id' => $bank->id,
            'kind' => 'blood_type_check',
            'notes' => 'فحص أولي',
        ]);
        $first->assertStatus(201);

        $second = $this->postJson('/api/v1/donor/voluntary-requests', [
            'bank_id' => $bank->id,
            'kind' => 'blood_type_check',
        ]);
        $second->assertStatus(409);
    }

    public function test_enforces_90_day_waiting_for_donation_but_allows_blood_type_check(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor([
            'last_donation_date' => now()->subDays(30)->toDateString(),
        ]);
        Sanctum::actingAs($donor);

        $donationRes = $this->postJson('/api/v1/donor/voluntary-requests', [
            'bank_id' => $bank->id,
            'kind' => 'donation',
        ]);
        $donationRes->assertStatus(409);

        $checkRes = $this->postJson('/api/v1/donor/voluntary-requests', [
            'bank_id' => $bank->id,
            'kind' => 'blood_type_check',
        ]);
        $checkRes->assertStatus(201);
    }

    public function test_optimistic_locking_rejects_stale_version_with_409(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor();
        $rep = $this->createRep($bank->id);

        $req = VoluntaryRequest::create([
            'donor_id' => $donor->id,
            'bank_id' => $bank->id,
            'kind' => 'donation',
            'status' => 'pending',
            'version' => 1,
        ]);

        Sanctum::actingAs($rep);

        $stale = $this->postJson("/api/v1/bank/voluntary-requests/{$req->id}/appointment", [
            'expected_version' => 99,
            'scheduled_at' => now()->addDays(2)->toIso8601String(),
        ]);
        $stale->assertStatus(409);
    }

    public function test_blood_type_verification_is_idempotent_by_reference(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor();
        $rep = $this->createRep($bank->id);
        Sanctum::actingAs($rep);

        $payload = [
            'donor_id' => $donor->id,
            'blood_type' => 'O+',
            'reference' => 'LAB-REF-2026-001',
            'exam_confirmed' => true,
        ];

        $first = $this->postJson('/api/v1/blood-type-verifications', $payload);
        $first->assertStatus(201)->assertJson(['idempotent' => false]);

        $second = $this->postJson('/api/v1/blood-type-verifications', $payload);
        $second->assertStatus(200)->assertJson(['idempotent' => true]);

        $this->assertDatabaseCount('blood_type_results', 1);
    }

    public function test_check_requires_confirmed_appointment_and_preserves_donation_history(): void
    {
        $bank = $this->createBank();
        $rep = $this->createRep($bank->id);
        $donor = $this->createDonor(['visible_to_banks' => false, 'is_available' => false]);
        $before = $donor->donorProfile;
        Sanctum::actingAs($donor);
        $path = '/api/v1/donor/voluntary-requests';
        $id = $this->postJson($path, ['kind' => 'blood_type_check', 'bank_id' => $bank->id, 'wants_to_donate' => true])
            ->assertCreated()->assertJsonPath('data.wants_to_donate', true)->json('data.id');
        $this->assertDatabaseCount('blood_request_notices', 2);
        $bankPath = "/api/v1/bank/voluntary-requests/$id";
        $result = ['submission_key' => 'aa930dcb-b280-4897-9fa2-7ef15da41386', 'exam_confirmed' => true, 'blood_type' => 'A+', 'expected_version' => 1];
        Sanctum::actingAs($this->createRep($this->createBank()->id));
        $this->postJson("$bankPath/blood-type-result", $result)->assertNotFound();
        Sanctum::actingAs($rep);
        $this->postJson("$bankPath/blood-type-result", $result)->assertConflict();
        $time = now()->addDays(2)->startOfSecond();
        $this->postJson("$bankPath/appointment", ['expected_version' => 1,
            'scheduled_at' => $time->copy()->setTimezone('+03:00')->toIso8601String()])
            ->assertOk()->assertJsonPath('data.appointment.scheduled_at', $time->toISOString())
            ->assertJsonMissingPath('data.request.donor.email');
        $this->postJson("$bankPath/decline", ['expected_version' => 2, 'reason' => 'already accepted'])->assertConflict();
        Sanctum::actingAs($donor);
        $reply = "$path/$id/appointment/reply";
        $this->putJson($reply, ['expected_version' => 2, 'status' => 'change_requested',
            'requested_at' => $time->toISOString()])->assertJsonValidationErrors('requested_at');
        $this->putJson($reply, ['expected_version' => 2, 'status' => 'accepted'])->assertOk();
        Sanctum::actingAs($rep);
        $result['expected_version'] = 3;
        $this->postJson("$bankPath/blood-type-result", $result)->assertJsonValidationErrors('reason');
        $result['reason'] = 'Lab correction';
        $reference = $this->postJson("$bankPath/blood-type-result", $result)->assertCreated()->json('data.reference');
        $this->assertMatchesRegularExpression('/^LAB-[0-9]{5}$/', $reference);
        $this->postJson("$bankPath/blood-type-result", $result)->assertOk()
            ->assertJsonPath('idempotent', true)->assertJsonPath('data.reference', $reference);
        $this->getJson($bankPath)->assertOk()
            ->assertJsonPath('data.wants_to_donate', true)->assertJsonPath('data.lab_reference', $reference);
        $this->assertDatabaseCount('blood_type_results', 1);
        $this->assertDatabaseHas('appointments', ['voluntary_request_id' => $id, 'status' => 'completed']);
        $this->assertDatabaseHas('voluntary_requests', ['id' => $id, 'status' => 'completed', 'version' => 4]);
        $after = $before->fresh();
        $this->assertEquals($before->last_donation_date, $after->last_donation_date);
        $this->assertSame($before->profile_version + 1, $after->profile_version);
        $this->assertSame($rep->id, $after->blood_type_verified_by_user_id);
        $this->assertFalse((bool) $after->visible_to_banks);
        Sanctum::actingAs($donor);
        $this->getJson("$path/active")->assertJsonPath('data', null);
    }

    public function test_independent_result_requires_authorized_search_and_fresh_profile(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor();
        $rep = $this->createRep($bank->id);
        $path = "/api/v1/bank/donors/$donor->id/blood-type-results";
        $data = ['blood_type' => 'O+', 'reference' => 'LAB-25', 'exam_confirmed' => true];
        Sanctum::actingAs($rep);
        $this->postJson($path, $data)->assertJsonValidationErrors('profile_version');
        $this->postJson($path, $data + ['profile_version' => 50])->assertConflict();
        $data['profile_version'] = $donor->donorProfile->profile_version;
        $this->postJson($path, $data)->assertCreated();
        $data['blood_type'] = 'A+';
        $this->postJson($path, $data)->assertConflict()->assertJsonPath('code', 'REFERENCE_CONFLICT');
        $donor->donorProfile()->update(['visible_to_banks' => false]);
        $this->postJson($path, $data)->assertNotFound();
        $rep->forceFill(['role' => UserRole::BankStaff])->save();
        $this->postJson($path, $data)->assertForbidden();
    }

    public function test_city_waiting_boundary_and_cancellation(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor(['city' => 'Rafah', 'last_donation_date' => now('Asia/Gaza')->subDays(90)->toDateString()]);
        Sanctum::actingAs($donor);
        $path = '/api/v1/donor/voluntary-requests';
        $payload = ['bank_id' => $bank->id, 'kind' => 'donation'];
        $this->postJson($path, $payload)->assertJsonValidationErrors('bank_id');
        $bank->update(['city' => 'Rafah', 'status' => 'suspended']);
        $this->postJson($path, $payload)->assertJsonValidationErrors('bank_id');
        $bank->update(['status' => 'active']);
        $id = $this->postJson($path, $payload)->assertCreated()->json('data.id');
        $this->postJson("$path/$id/cancel", ['expected_version' => 1])->assertOk();
        $this->postJson($path, $payload)->assertCreated();
    }

    public function test_suspending_either_party_releases_slots_and_deleting_bank_preserves_history(): void
    {
        $admin = User::factory()->create(['role' => UserRole::SystemAdmin, 'status' => UserStatus::Active, 'email_verified_at' => now()]);
        $bank = $this->createBank();
        $rep = $this->createRep($bank->id);
        $donor = $this->createDonor();
        $suspend = ['status' => 'suspended', 'reason' => 'Temporary suspension'];
        foreach (['donor', 'bank'] as $party) {
            Sanctum::actingAs($donor);
            $id = $this->postJson('/api/v1/donor/voluntary-requests', ['bank_id' => $bank->id, 'kind' => 'donation'])
                ->assertCreated()->json('data.id');
            Sanctum::actingAs($rep);
            $this->getJson('/api/v1/bank/notifications')->assertJsonPath('data.0.voluntary_request_id', $id);
            $this->postJson("/api/v1/bank/voluntary-requests/$id/appointment",
                ['expected_version' => 1, 'scheduled_at' => now()->addDay()->toISOString()])->assertOk();
            Sanctum::actingAs($admin);
            $url = $party === 'bank' ? "/api/v1/banks/$bank->id/status" : "/api/v1/admin/users/$donor->id/status";
            $this->patchJson($url, $suspend)->assertOk();
            $this->assertDatabaseHas('appointments', ['voluntary_request_id' => $id, 'status' => 'cancelled']);
            $this->assertDatabaseHas('voluntary_requests', ['id' => $id, 'status' => 'cancelled']);
            if ($party === 'donor') {
                $this->patchJson($url, ['status' => 'active'])->assertOk();
            }
        }
        $this->deleteJson("/api/v1/banks/$bank->id/permanent")->assertOk();
        $this->assertDatabaseHas('voluntary_requests', ['id' => $id, 'bank_id' => null]);
        $this->assertDatabaseHas('appointments', ['voluntary_request_id' => $id, 'bank_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => null, 'action' => 'voluntary_appointment_proposed']);
    }

    public function test_unknown_type_and_appointment_negotiation_use_latest_version(): void
    {
        $bank = $this->createBank();
        $donor = $this->createDonor(['blood_type' => null, 'blood_type_status' => BloodTypeStatus::Unknown, 'donation_history_verified_at' => null]);
        $rep = $this->createRep($bank->id);
        Sanctum::actingAs($donor);
        $path = '/api/v1/donor/voluntary-requests';
        $this->postJson($path, ['bank_id' => $bank->id, 'kind' => 'donation'])->assertJsonValidationErrors('kind');
        $id = $this->postJson($path, ['bank_id' => $bank->id, 'kind' => 'blood_type_check'])->assertCreated()->json('data.id');
        $schedule = "/api/v1/bank/voluntary-requests/$id/appointment";
        $reply = "$path/$id/appointment/reply";
        Sanctum::actingAs($rep);
        $this->postJson($schedule, ['expected_version' => 1, 'scheduled_at' => now()->addDay()->toISOString()])->assertOk();
        Sanctum::actingAs($donor);
        $newTime = now()->addDays(3)->toISOString();
        $this->putJson($reply, ['expected_version' => 2, 'status' => 'change_requested', 'requested_at' => $newTime])->assertOk();
        Sanctum::actingAs($rep);
        $this->postJson($schedule, ['expected_version' => 3, 'scheduled_at' => $newTime])->assertOk();
        Sanctum::actingAs($donor);
        $this->putJson($reply, ['expected_version' => 2, 'status' => 'accepted'])->assertConflict();
        $this->putJson($reply, ['expected_version' => 4, 'status' => 'accepted'])->assertOk()->assertJsonPath('data.request.version', 5);
        Sanctum::actingAs($rep);
        $this->postJson("/api/v1/bank/voluntary-requests/$id/blood-type-result", [
            'expected_version' => 5, 'blood_type' => 'AB+', 'reference' => 'LAB-90', 'exam_confirmed' => true,
            'history_status' => 'never_donated',
        ])->assertCreated()->assertJsonPath('data.history_status', 'never_donated');
        $this->assertNull($donor->fresh()->donorProfile->last_donation_date);
        $this->assertNotNull($donor->fresh()->donorProfile->donation_history_verified_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'RECORD_DONOR_HISTORY']);
        $this->patchJson("/api/v1/bank/donors/{$donor->id}/donation-history", [
            'history_status' => 'recorded', 'last_donation_date' => now('Asia/Gaza')->toDateString(),
        ])->assertConflict()->assertJsonPath('code', 'DONATION_HISTORY_LOCKED');
        $this->assertSame(BloodTypeStatus::Verified, $donor->fresh()->donorProfile->blood_type_status);
        $this->assertDatabaseHas('blood_request_notices', ['type' => 'blood_type_verified', 'voluntary_request_id' => $id]);
    }

    public function test_database_refuses_duplicate_active_requests_even_without_controller(): void
    {
        $values = ['donor_id' => $this->createDonor()->id, 'bank_id' => $this->createBank()->id,
            'kind' => 'blood_type_check', 'status' => 'pending', 'version' => 1];
        VoluntaryRequest::create($values);
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        VoluntaryRequest::create(array_replace($values, ['status' => 'accepted', 'kind' => 'donation']));
    }
}

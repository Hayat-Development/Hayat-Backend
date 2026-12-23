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
            'email' => 'bank-' . uniqid() . '@example.com',
            'phone' => '059' . random_int(1000000, 9999999),
            'city' => 'Gaza',
            'region' => 'Gaza Strip',
            'status' => 'active',
        ]);
    }

    private function createDonor(array $profileOverrides = []): User
    {
        $nationalId = '9' . random_int(10000000, 99999999);

        $donor = User::create([
            'name' => 'متبرع اختبار',
            'email' => 'donor-' . uniqid() . '@example.com',
            'phone' => '059' . random_int(1000000, 9999999),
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
}

<?php

namespace Tests\Feature\Api\V1;

use App\Enums\BloodTypeStatus;
use App\Enums\UserRole;
use App\Models\BloodBank;
use App\Models\BloodTypeResult;
use App\Models\DonorProfile;
use App\Models\User;
use App\Models\VoluntaryRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DonationLedgerTest extends TestCase
{
    use RefreshDatabase;

    private const BANK = '/api/v1/bank';

    private const DONOR = '/api/v1/donor';

    private const ADMIN = '/api/v1/admin/donations';

    public function test_last_campaign_unit_fulfills_and_releases_the_remaining_donor(): void
    {
        $rep = $this->member();
        $first = $this->donor();
        $second = $this->donor();
        Sanctum::actingAs($rep);
        $id = $this->postJson(self::BANK.'/requests', ['blood_type' => 'O+', 'units' => 1, 'priority' => 'normal'])
            ->assertCreated()->json('data.id');
        Sanctum::actingAs($first);
        $response = $this->putJson(self::DONOR."/requests/$id/response", ['status' => 'accepted'])->assertOk()->json('data.id');
        Sanctum::actingAs($second);
        $other = $this->putJson(self::DONOR."/requests/$id/response", ['status' => 'accepted'])->assertOk()->json('data.id');
        Sanctum::actingAs($rep);
        foreach ([$response, $other] as $slot) {
            $this->postJson(self::BANK."/requests/$id/responses/$slot/appointment", [
                'expected_version' => 0, 'scheduled_at' => now()->addHour()->toISOString(),
            ])->assertOk();
        }
        Sanctum::actingAs($first);
        $this->putJson(self::DONOR."/requests/$id/appointment/reply", ['expected_version' => 1, 'status' => 'accepted'])->assertOk();
        Sanctum::actingAs($rep);
        $this->getJson(self::BANK."/requests/$id/responses")->assertJsonFragment(['can_record_donation' => true]);
        $payload = $this->payload($first, 'campaign') + ['campaign_id' => $id, 'response_id' => $response];
        $created = $this->postJson(self::BANK.'/donations', $payload)->assertCreated()
            ->assertJsonPath('data.campaign.status', 'fulfilled')->assertJsonPath('data.campaign.confirmed_donations', 1)
            ->assertJsonPath('data.points_awarded', 5)->assertJsonPath('data.waiting.remaining_days', 90);
        $record = $created->json('data.id');
        $this->assertMatchesRegularExpression('/^DON-\d{6,}$/', $created->json('data.public_ref'));
        $this->postJson(self::BANK.'/donations', $payload)->assertOk()->assertJsonPath('data.id', $record)->assertJsonPath('idempotent', true);
        $this->postJson(self::BANK.'/donations', $this->payload($second, 'campaign') + ['campaign_id' => $id, 'response_id' => $other])
            ->assertConflict();
        $this->assertDatabaseCount('point_transactions', 1);
        $this->assertDatabaseHas('appointments', ['response_id' => $response, 'status' => 'completed']);
        $this->assertDatabaseHas('appointments', ['response_id' => $other, 'status' => 'cancelled']);
        $this->assertDatabaseHas('blood_request_responses', ['id' => $other, 'status' => 'accepted', 'active_donor_id' => null]);
        $this->getJson(self::BANK."/requests/$id")->assertJsonPath('data.confirmed_donations', 1);
        $this->assertDatabaseHas('blood_request_notices', ['bank_id' => $rep->blood_bank_id, 'type' => 'campaign_fulfilled']);

        Sanctum::actingAs($this->member());
        $this->getJson(self::BANK."/donations/$record")->assertNotFound();
        $this->getJson(self::BANK.'/donations')->assertJsonCount(0, 'data');
        $this->postJson(self::ADMIN."/$record/reverse", [])->assertForbidden();
        Sanctum::actingAs($second);
        $this->getJson(self::DONOR."/donations/$record")->assertNotFound();
        Sanctum::actingAs($first);
        $this->getJson(self::DONOR.'/points')->assertJsonPath('summary.points_balance', 5)->assertJsonPath('data.0.amount', 5);
        $this->getJson(self::DONOR.'/profile')->assertJsonPath('data.confirmed_donations', 1);
        $this->getJson(self::DONOR.'/notifications')->assertJsonFragment(['donation_id' => $record]);

        Sanctum::actingAs(User::factory()->create(['role' => UserRole::SystemAdmin]));
        $this->postJson(self::ADMIN."/$record/reverse", [
            'reason' => 'Correcting the recorded institution reference', 'submission_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('data.campaign.status', 'fulfilled')
            ->assertJsonPath('data.campaign.confirmed_donations', 0);
        $replacement = array_diff_key($this->payload($first, 'campaign'), array_flip(['source', 'donor_id']));
        $this->postJson(self::ADMIN."/$record/replace", $replacement)->assertCreated()
            ->assertJsonPath('data.campaign.status', 'fulfilled')->assertJsonPath('data.campaign.confirmed_donations', 1);
        $this->assertDatabaseHas('blood_request_responses', ['id' => $other, 'active_donor_id' => null]);
    }

    public function test_direct_history_serializes_normalized_reference_and_reversal_preserves_baseline(): void
    {
        $rep = $this->member();
        $baseline = now('Asia/Gaza')->subDays(90)->toDateString();
        $donor = $this->donor(['last_donation_date' => $baseline]);
        $staff = User::factory()->create(['role' => UserRole::BankStaff, 'blood_bank_id' => $rep->blood_bank_id]);
        Sanctum::actingAs($staff);
        $payload = $this->payload($donor, 'direct');
        $this->postJson(self::BANK.'/donations', array_replace($payload, [
            'donated_on' => now('Asia/Gaza')->subDay()->toDateString(),
        ]))->assertConflict()->assertJsonPath('code', 'WAITING_PERIOD');
        $record = $this->postJson(self::BANK.'/donations', $payload)->assertCreated()->json('data.id');
        $this->postJson(self::BANK.'/donations', array_replace($payload, [
            'submission_key' => (string) Str::uuid(), 'institution_reference' => strtolower($payload['institution_reference']),
        ]))->assertConflict()->assertJsonPath('code', 'DUPLICATE_REFERENCE');
        $this->postJson(self::BANK.'/donations', array_replace($payload, ['institution_reference' => 'OTHER-42']))
            ->assertConflict()->assertJsonPath('code', 'SUBMISSION_CONFLICT');

        Sanctum::actingAs(User::factory()->create(['role' => UserRole::SystemAdmin]));
        $correction = ['reason' => 'Incorrect entry for donor', 'submission_key' => (string) Str::uuid()];
        $this->postJson(self::ADMIN."/$record/reverse", $correction)->assertOk()
            ->assertJsonPath('data.waiting.last_donation_date', $baseline)->assertJsonPath('data.summary.points_balance', 0)
            ->assertJsonPath('data.point_transactions.1.amount', -5)->assertJsonPath('data.status', 'reversed');
        $this->postJson(self::ADMIN."/$record/reverse", $correction)->assertOk()->assertJsonPath('idempotent', true);
        $this->postJson(self::ADMIN."/$record/reverse", array_replace($correction, ['submission_key' => (string) Str::uuid()]))
            ->assertConflict()->assertJsonPath('code', 'ALREADY_REVERSED');
        $reentry = array_diff_key($this->payload($donor, 'direct'), array_flip(['source', 'donor_id']));
        $this->postJson(self::ADMIN."/$record/replace", $reentry)->assertCreated()
            ->assertJsonPath('data.replacement_for_id', $record)->assertJsonPath('data.summary.points_balance', 5);
        $this->assertDatabaseCount('point_transactions', 3);

        $donor->forceDelete();
        $this->getJson(self::ADMIN."/$record")->assertOk()->assertJsonPath('data.donor_id', null)
            ->assertJsonPath('data.donor_name', $donor->name)->assertJsonPath('data.point_transactions.1.amount', -5);
    }

    public function test_voluntary_and_completed_exam_confirm_without_counting_toward_campaigns(): void
    {
        $rep = $this->member();
        Sanctum::actingAs($rep);
        foreach (['voluntary', 'check_and_donate'] as $source) {
            $donor = $this->donor();
            $exam = $source === 'check_and_donate';
            $request = VoluntaryRequest::create([
                'bank_id' => $rep->blood_bank_id, 'donor_id' => $donor->id,
                'kind' => $exam ? 'blood_type_check' : 'donation', 'status' => $exam ? 'completed' : 'accepted',
                'version' => 2, 'wants_to_donate' => $exam,
            ]);
            $payload = $this->payload($donor, $source) + ['voluntary_request_id' => $request->id];
            if ($exam) {
                $this->postJson(self::BANK.'/donations', $payload)->assertConflict();
                BloodTypeResult::create([
                    'bank_id' => $rep->blood_bank_id, 'donor_id' => $donor->id,
                    'verified_by' => $rep->id, 'voluntary_request_id' => $request->id, 'reference' => 'LAB-00001',
                    'blood_type' => 'O-', 'exam_confirmed' => true, 'profile_version' => 1, 'verified_at' => now(),
                ]);
            } else {
                $this->postJson(self::BANK.'/donations', $this->payload($donor, 'direct'))->assertConflict();
            }
            $this->postJson(self::BANK.'/donations', $payload)->assertCreated()->assertJsonPath('data.campaign', null);
            $this->assertSame('completed', $request->fresh()->status);
            $this->assertSame($exam ? 2 : 3, $request->fresh()->version);
        }
        $this->assertDatabaseCount('donations', 2);
        $this->assertDatabaseCount('point_transactions', 2);
    }

    public function test_missing_history_and_atomic_points_failure_leave_no_confirmed_donation(): void
    {
        $rep = $this->member();
        $donor = $this->donor(['donation_history_verified_at' => null]);
        Sanctum::actingAs($rep);
        $payload = $this->payload($donor, 'direct');
        $this->postJson(self::BANK.'/donations', $payload)->assertConflict()->assertJsonPath('code', 'HISTORY_UNVERIFIED');
        $donor->donorProfile()->update(['donation_history_verified_at' => now()]);
        DB::unprepared("CREATE TEMP TRIGGER reject_points BEFORE INSERT ON point_transactions BEGIN SELECT RAISE(ABORT, 'reject test points'); END");
        $this->postJson(self::BANK.'/donations', $payload)->assertServerError();
        $this->assertDatabaseCount('donations', 0);
        $this->assertDatabaseCount('point_transactions', 0);
        $this->assertNull($donor->donorProfile()->first()->last_donation_date);
        DB::unprepared('DROP TRIGGER reject_points');
        $this->postJson(self::BANK.'/donations', $payload)->assertCreated();
    }

    public function test_confirmation_requires_valid_event_date_and_access_to_the_donor(): void
    {
        $rep = $this->member();
        $donor = $this->donor();
        $hidden = $this->donor(['visible_to_banks' => false]);
        $payload = $this->payload($donor, 'direct');
        $today = now('Asia/Gaza');
        Sanctum::actingAs($rep);
        $this->postJson(self::BANK.'/donations', array_replace($payload, ['donation_confirmed' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('donation_confirmed');
        $this->postJson(self::BANK.'/donations', array_replace($payload, ['donated_on' => $today->copy()->addDay()->toDateString()]))
            ->assertUnprocessable()->assertJsonValidationErrors('donated_on');
        $this->postJson(self::BANK.'/donations', array_replace($payload, ['donated_on' => $today->copy()->subDays(8)->toDateString()]))
            ->assertConflict()->assertJsonPath('code', 'DONATION_DATE_TOO_OLD');
        $this->postJson(self::BANK.'/donations', $this->payload($hidden, 'direct'))->assertNotFound();
        $this->assertDatabaseCount('point_transactions', 0);
        $this->postJson(self::BANK.'/donations', array_replace($payload, ['donated_on' => $today->copy()->subDays(7)->toDateString()]))
            ->assertCreated()->assertJsonPath('data.waiting.remaining_days', 83);
    }

    private function member(): User
    {
        $bank = BloodBank::create([
            'name' => 'مؤسسة اختبار '.Str::random(8), 'email' => fake()->unique()->safeEmail(),
            'phone' => fake()->unique()->numerify('08#######'),
            'region' => 'غزة', 'city' => 'غزة', 'area' => 'البلد', 'status' => 'active',
        ]);

        return User::factory()->create(['role' => UserRole::BloodBankRep, 'blood_bank_id' => $bank->id]);
    }

    private function donor(array $profile = []): User
    {
        $donor = User::factory()->create();
        DonorProfile::factory()->for($donor)->create($profile + [
            'city' => 'غزة', 'blood_type' => 'O-', 'blood_type_status' => BloodTypeStatus::Verified,
            'donation_history_verified_at' => now(), 'visible_to_banks' => true, 'is_available' => true,
        ]);

        return $donor;
    }

    private function payload(User $donor, string $source): array
    {
        return [
            'donor_id' => $donor->id, 'source' => $source, 'donated_on' => now('Asia/Gaza')->toDateString(),
            'donation_confirmed' => true, 'institution_reference' => 'REF-'.Str::upper(Str::random(12)),
            'submission_key' => (string) Str::uuid(),
        ];
    }
}

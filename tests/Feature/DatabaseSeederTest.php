<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\BloodBank;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_does_not_recreate_a_permanently_deleted_institution(): void
    {
        $this->seed(DatabaseSeeder::class);
        $bank = BloodBank::where('email', 'bloodbank@shifa.ps')->firstOrFail();
        $bank->users()->firstOrFail()->forceDelete();
        $bank->forceDelete();

        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseMissing('blood_banks', ['email' => 'bloodbank@shifa.ps']);
        $this->assertDatabaseMissing('users', ['email' => 'rep.shifa@hayat.ps']);
    }

    public function test_it_seeds_an_active_admin_and_sample_hospitals(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::query()->where('email', 'admin@hayat.ps')->firstOrFail();

        $this->assertSame(UserRole::SystemAdmin, $admin->role);
        $this->assertSame(UserStatus::Active, $admin->status);
        $this->assertNotNull($admin->email_verified_at);
        $this->assertTrue(Hash::check('Admin12345', $admin->password));
        $this->assertSame(4, BloodBank::query()->count());
        $this->assertSame(4, User::query()->where('role', UserRole::BloodBankRep)->count());
    }

    public function test_seeder_can_be_run_more_than_once(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, User::query()->where('email', 'admin@hayat.ps')->count());
        $this->assertSame(4, BloodBank::query()->count());
    }

    public function test_seeding_does_not_recreate_deleted_demo_records(): void
    {
        $this->seed(DatabaseSeeder::class);
        $bank = BloodBank::where('email', 'bloodbank@shifa.ps')->firstOrFail();
        $representative = User::where('email', 'rep.nasser@hayat.ps')->firstOrFail();

        $bank->delete();
        $representative->delete();
        $this->seed(DatabaseSeeder::class);

        $this->assertSoftDeleted($bank);
        $this->assertSoftDeleted($representative);
        $this->assertSame(4, BloodBank::withTrashed()->count());
        $this->assertSame(5, User::withTrashed()->count());
    }
}

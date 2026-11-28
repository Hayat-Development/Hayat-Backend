<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\BloodBank;
use App\Models\User;
use App\Support\NationalIdProtector;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        DB::transaction(fn () => $this->seedDemoData());
    }

    private function seedDemoData(): void
    {
        // The protected demo administrator is installed in the same transaction as the fixtures.
        if (User::withTrashed()->where('email', 'admin@hayat.ps')->exists()) {
            return;
        }

        $nationalIds = app(NationalIdProtector::class);

        User::query()->updateOrCreate(
            ['email' => 'admin@hayat.ps'],
            [
                'name' => 'مدير نظام حياة',
                'phone' => '0590000001',
                'national_id' => '900000001',
                'national_id_hash' => $nationalIds->fingerprint('900000001'),
                'role' => UserRole::SystemAdmin,
                'status' => UserStatus::Active,
                'email_verified_at' => now(),
                'password' => 'Admin12345',
                'blood_bank_id' => null,
            ]
        );

        $hospitals = [
            [
                'name' => 'مجمع الشفاء الطبي',
                'email' => 'bloodbank@shifa.ps',
                'phone' => '082860000',
                'region' => 'غزة، الرمال',
                'address' => 'شارع الوحدة، غزة',
                'rep_name' => 'ممثل مستشفى الشفاء',
                'rep_email' => 'rep.shifa@hayat.ps',
                'rep_phone' => '0590000011',
                'rep_national_id' => '900000011',
            ],
            [
                'name' => 'مستشفى ناصر الطبي',
                'email' => 'bloodbank@nasser.ps',
                'phone' => '082060000',
                'region' => 'خانيونس',
                'address' => 'شارع البحر، خانيونس',
                'rep_name' => 'ممثل مستشفى ناصر',
                'rep_email' => 'rep.nasser@hayat.ps',
                'rep_phone' => '0590000012',
                'rep_national_id' => '900000012',
            ],
            [
                'name' => 'مستشفى شهداء الأقصى',
                'email' => 'bloodbank@alaqsa.ps',
                'phone' => '082530000',
                'region' => 'دير البلح',
                'address' => 'وسط دير البلح',
                'rep_name' => 'ممثل مستشفى شهداء الأقصى',
                'rep_email' => 'rep.alaqsa@hayat.ps',
                'rep_phone' => '0590000013',
                'rep_national_id' => '900000013',
            ],
            [
                'name' => 'المستشفى الإندونيسي',
                'email' => 'bloodbank@indonesian.ps',
                'phone' => '082470000',
                'region' => 'شمال غزة، بيت لاهيا',
                'address' => 'تل الزعتر، بيت لاهيا',
                'rep_name' => 'ممثل المستشفى الإندونيسي',
                'rep_email' => 'rep.indonesian@hayat.ps',
                'rep_phone' => '0590000014',
                'rep_national_id' => '900000014',
            ],
        ];

        foreach ($hospitals as $hospital) {
            if (BloodBank::onlyTrashed()->where('email', $hospital['email'])->exists()) {
                continue;
            }

            $bank = BloodBank::query()->updateOrCreate(
                ['email' => $hospital['email']],
                [
                    'name' => $hospital['name'],
                    'phone' => $hospital['phone'],
                    'region' => $hospital['region'],
                    'address' => $hospital['address'],
                    'status' => 'active',
                ]
            );

            if (User::onlyTrashed()->where('email', $hospital['rep_email'])->exists()) {
                continue;
            }

            User::query()->updateOrCreate(
                ['email' => $hospital['rep_email']],
                [
                    'name' => $hospital['rep_name'],
                    'phone' => $hospital['rep_phone'],
                    'national_id' => $hospital['rep_national_id'],
                    'national_id_hash' => $nationalIds->fingerprint($hospital['rep_national_id']),
                    'role' => UserRole::BloodBankRep,
                    'status' => UserStatus::Active,
                    'email_verified_at' => now(),
                    'password' => 'Hospital12345',
                    'blood_bank_id' => $bank->id,
                ]
            );
        }
    }
}

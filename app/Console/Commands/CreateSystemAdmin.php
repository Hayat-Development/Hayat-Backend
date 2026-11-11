<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use App\Rules\UniqueNationalId;
use App\Support\Digits;
use App\Support\NationalIdProtector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CreateSystemAdmin extends Command
{
    protected $signature = 'hayat:make-admin';

    protected $description = 'Create a verified Hayat system administrator';

    public function handle(NationalIdProtector $nationalIds): int
    {
        $data = [
            'name' => trim((string) $this->ask('الاسم الكامل')),
            'email' => mb_strtolower(trim((string) $this->ask('البريد الإلكتروني'))),
            'phone' => Digits::normalize((string) $this->ask('رقم الجوال (059XXXXXXX)')),
            'national_id' => Digits::normalize((string) $this->secret('رقم الهوية (9 أرقام)')),
            'password' => (string) $this->secret('كلمة المرور'),
            'password_confirmation' => (string) $this->secret('تأكيد كلمة المرور'),
        ];

        $email = Rule::email()->rfcCompliant();

        if (config('hayat.registration.require_email_dns')) {
            $email->validateMxRecord();
        }

        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'email' => ['required', 'string', 'max:254', $email, Rule::unique(User::class, 'email')],
            'phone' => ['required', 'regex:/^059\d{7}$/', Rule::unique(User::class, 'phone')],
            'national_id' => ['required', 'regex:/^\d{9}$/', app(UniqueNationalId::class)],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->mixedCase()->numbers()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($data, $nationalIds): void {
            $admin = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'phone' => $data['phone'],
                'national_id' => $data['national_id'],
                'national_id_hash' => $nationalIds->fingerprint($data['national_id']),
                'role' => UserRole::SystemAdmin,
                'status' => UserStatus::Active,
                'password' => $data['password'],
            ]);

            $admin->forceFill(['email_verified_at' => now()])->save();
        });

        $this->info('تم إنشاء مدير النظام وتفعيل حسابه بنجاح.');

        return self::SUCCESS;
    }
}

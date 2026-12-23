<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateSystemAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_creates_a_verified_system_admin(): void
    {
        $this->artisan('hayat:make-admin')
            ->expectsQuestion('الاسم الكامل', 'Admin User')
            ->expectsQuestion('البريد الإلكتروني', 'admin@gmail.com')
            ->expectsQuestion('رقم الجوال (059XXXXXXX)', '0594444444')
            ->expectsQuestion('رقم الهوية (9 أرقام)', '444444444')
            ->expectsQuestion('كلمة المرور', 'AdminPass1')
            ->expectsQuestion('تأكيد كلمة المرور', 'AdminPass1')
            ->expectsOutput('تم إنشاء مدير النظام وتفعيل حسابه بنجاح.')
            ->assertSuccessful();

        $admin = User::query()->where('email', 'admin@gmail.com')->firstOrFail();
        $this->assertSame(UserRole::SystemAdmin, $admin->role);
        $this->assertSame(UserStatus::Active, $admin->status);
        $this->assertNotNull($admin->email_verified_at);
    }
}

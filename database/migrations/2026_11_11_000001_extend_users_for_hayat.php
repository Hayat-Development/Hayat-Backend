<?php

use App\Enums\UserRole;
use App\Enums\UserStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('phone', 10)->unique()->after('email');
            $table->text('national_id')->after('phone');
            $table->char('national_id_hash', 64)->unique()->after('national_id');
            $table->string('role', 40)->default(UserRole::Donor->value)->index()->after('national_id_hash');
            $table->string('status', 40)->default(UserStatus::PendingVerification->value)->index()->after('role');
            $table->timestamp('last_login_at')->nullable()->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['phone']);
            $table->dropUnique(['national_id_hash']);
            $table->dropIndex(['role']);
            $table->dropIndex(['status']);
            $table->dropColumn([
                'phone',
                'national_id',
                'national_id_hash',
                'role',
                'status',
                'last_login_at',
            ]);
        });
    }
};

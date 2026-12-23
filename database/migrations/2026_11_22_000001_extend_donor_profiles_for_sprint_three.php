<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table): void {
            $table->boolean('is_available')->default(true);
            $table->boolean('visible_to_banks')->default(true);
            $table->boolean('notify_enabled')->default(true);
            $table->unsignedInteger('profile_version')->default(1);
            $table->foreignId('blood_type_verified_by_blood_bank_id')->nullable()
                ->constrained('blood_banks')->nullOnDelete();
            $table->foreignId('blood_type_verified_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamp('blood_type_verified_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('blood_type_verified_by_blood_bank_id');
            $table->dropConstrainedForeignId('blood_type_verified_by_user_id');
            $table->dropColumn([
                'is_available', 'visible_to_banks', 'notify_enabled',
                'profile_version', 'blood_type_verified_at',
            ]);
        });
    }
};

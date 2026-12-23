<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blood_banks', function (Blueprint $table): void {
            $table->text('suspension_reason')->nullable()->after('status');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->text('suspension_reason')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('blood_banks', function (Blueprint $table): void {
            $table->dropColumn('suspension_reason');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('suspension_reason');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donation_requests', function (Blueprint $table): void {
            $table->dropForeign(['blood_bank_id']);
            $table->unsignedBigInteger('blood_bank_id')->nullable()->change();
            $table->foreign('blood_bank_id')->references('id')->on('users')->nullOnDelete();
            $table->foreignId('institution_id')->nullable()->constrained('blood_banks')->nullOnDelete();
            $table->string('institution_name')->nullable();
            $table->timestamp('institution_archived_at')->nullable();
        });
        Schema::table('donation_responses', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restoring cascading foreign keys could remove preserved donation history.');
    }
};

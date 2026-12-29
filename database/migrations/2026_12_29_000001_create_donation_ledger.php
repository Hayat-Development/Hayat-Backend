<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donor_profiles', function (Blueprint $table): void {
            $table->date('baseline_last_donation_date')->nullable();
            $table->timestamp('baseline_verified_at')->nullable();
        });

        Schema::create('donations', function (Blueprint $table): void {
            $table->id();
            $table->string('public_ref', 32)->nullable()->unique();
            $table->foreignId('bank_id')->nullable()->constrained('blood_banks')->nullOnDelete();
            $table->foreignId('donor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('blood_requests')->nullOnDelete();
            $table->foreignId('response_id')->nullable()->constrained('blood_request_responses')->nullOnDelete();
            $table->foreignId('voluntary_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('blood_type_result_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('replacement_for_id')->nullable()->constrained('donations')->restrictOnDelete();
            $table->string('bank_name');
            $table->string('donor_name');
            $table->string('confirmed_by_name');
            $table->string('blood_type', 3);
            $table->string('source', 24);
            $table->date('donated_on');
            $table->string('institution_reference', 80);
            $table->string('status', 12)->default('confirmed');
            $table->uuid('submission_key')->unique();
            $table->string('submission_fingerprint', 64);
            $table->timestamp('confirmed_at');
            $table->unique(['bank_id', 'institution_reference']);
            $table->index(['bank_id', 'donated_on', 'status']);
            $table->index(['donor_id', 'status', 'donated_on']);
            $table->index(['campaign_id', 'status']);
            $table->index(['response_id', 'status']);
            $table->index(['voluntary_request_id', 'status']);
        });

        Schema::create('point_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('donor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('donation_id')->constrained()->restrictOnDelete();
            $table->string('type', 12);
            $table->smallInteger('amount');
            $table->timestamp('created_at');
            $table->unique(['donation_id', 'type']);
            $table->index(['donor_id', 'created_at']);
        });

        Schema::create('donation_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('donation_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('corrected_by_name');
            $table->string('reason', 400);
            $table->timestamp('corrected_at');
            $table->uuid('submission_key')->unique();
        });

        Schema::table('blood_request_notices', function (Blueprint $table): void {
            $table->foreignId('donation_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('blood_request_notices', fn (Blueprint $table) => $table->dropConstrainedForeignId('donation_id'));
        Schema::dropIfExists('donation_corrections');
        Schema::dropIfExists('point_transactions');
        Schema::dropIfExists('donations');
        Schema::table('donor_profiles', fn (Blueprint $table) => $table->dropColumn([
            'baseline_last_donation_date', 'baseline_verified_at',
        ]));
    }
};

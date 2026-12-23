<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voluntary_request_id')->nullable()->constrained('voluntary_requests')->cascadeOnDelete();
            $table->unsignedBigInteger('response_id')->nullable()->index();
            $table->unsignedBigInteger('blood_request_id')->nullable()->index();
            $table->foreignId('bank_id')->constrained('blood_banks')->cascadeOnDelete();
            $table->foreignId('donor_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('scheduled_at');
            $table->enum('status', ['proposed', 'change_requested', 'accepted', 'completed', 'cancelled'])->default('proposed');
            $table->unsignedInteger('appointment_version')->default(0);
            $table->string('note', 400)->nullable();
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->index(['donor_id', 'status']);
            $table->index(['bank_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appointments');
    }
};
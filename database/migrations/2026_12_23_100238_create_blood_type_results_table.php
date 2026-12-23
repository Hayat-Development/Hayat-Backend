<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_type_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('voluntary_request_id')->nullable()->constrained('voluntary_requests')->nullOnDelete();
            $table->foreignId('donor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('bank_id')->constrained('blood_banks')->cascadeOnDelete();
            $table->foreignId('verified_by')->constrained('users')->cascadeOnDelete();
            $table->string('blood_type', 10);
            $table->string('previous_blood_type', 10)->nullable();
            $table->string('reference', 80);
            $table->boolean('exam_confirmed')->default(false);
            $table->string('reason', 400)->nullable();
            $table->unsignedInteger('profile_version')->default(1);
            $table->timestamp('verified_at');
            $table->timestamps();

            $table->unique(['bank_id', 'donor_id', 'reference']);
            $table->index(['donor_id', 'verified_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_type_results');
    }
};
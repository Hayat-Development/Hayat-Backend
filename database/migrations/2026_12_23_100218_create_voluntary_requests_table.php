<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voluntary_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('bank_id')->constrained('blood_banks')->cascadeOnDelete();
            $table->enum('kind', ['donation', 'blood_type_check']);
            $table->enum('status', ['pending', 'accepted', 'declined', 'cancelled', 'completed'])->default('pending');
            $table->string('notes', 400)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('decision_reason', 400)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['donor_id', 'status']);
            $table->index(['bank_id', 'status', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voluntary_requests');
    }
};
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_request_responses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('blood_requests');
            $table->foreignId('donor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('active_donor_id')->nullable()->unique()->constrained('users')->nullOnDelete();
            $table->string('donor_name', 120);
            $table->string('status', 16);
            $table->timestamp('responded_at');
            $table->timestamp('released_at')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->unique(['request_id', 'donor_id']);
        });

        Schema::create('blood_request_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('request_id')->constrained('blood_requests');
            $table->foreignId('donor_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->foreignId('bank_id')->nullable()->constrained('blood_banks')->cascadeOnDelete();
            $table->string('event_key', 120)->unique();
            $table->string('type', 40);
            $table->string('title');
            $table->text('body');
            $table->timestamp('created_at');
            $table->timestamp('read_at')->nullable();
            $table->index(['donor_id', 'read_at']);
            $table->index(['bank_id', 'read_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_request_notices');
        Schema::dropIfExists('blood_request_responses');
    }
};

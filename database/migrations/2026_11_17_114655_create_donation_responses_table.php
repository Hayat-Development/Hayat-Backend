<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
      Schema::create('donation_responses', function (Blueprint $table) {
    $table->id();
    $table->foreignId('donation_request_id')->constrained('donation_requests')->onDelete('cascade');
    $table->foreignId('user_id')->constrained('users')->onDelete('cascade'); // المتبرع
    $table->enum('status', ['pending', 'accepted', 'rejected', 'completed'])->default('pending');
    $table->text('notes')->nullable();
    $table->timestamps();
});
        
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('donation_responses');
    }
};

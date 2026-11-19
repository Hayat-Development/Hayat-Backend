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
    Schema::create('donation_requests', function (Blueprint $table) {
        $table->id();
        $table->foreignId('blood_bank_id')->constrained('users')->onDelete('cascade'); // بنك الدم الطالب للدم
        $table->string('blood_type', 10); // فصيلة الدم المطلوبة
        $table->integer('quantity'); // عدد الوحدات المطلوبة
        $table->enum('urgency', ['normal', 'urgent', 'critical'])->default('normal'); // درجة الإلحاح
        $table->text('notes')->nullable(); // ملاحظات إضافية
        $table->enum('status', ['pending', 'fulfilled', 'cancelled'])->default('pending'); // حالة الطلب
        $table->timestamps();
    });

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('donation_requests');
    }
};

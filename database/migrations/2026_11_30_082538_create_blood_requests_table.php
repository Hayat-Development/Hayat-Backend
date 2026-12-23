<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blood_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_id')->constrained('blood_banks')->onDelete('cascade'); // ربط الطلب ببك الدم
            $table->enum('blood_type', ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-']); // الفصيلة المطلوبة
            $table->unsignedTinyInteger('units'); // عدد الوحدات (من 1 إلى 100)
            $table->enum('priority', ['normal', 'high', 'critical'])->default('normal'); // الأولوية
            $table->text('notes')->nullable(); // تعليمات الحضور (اختياري حتى 400 حرف)
            $table->enum('status', ['active', 'cancelled', 'fulfilled'])->default('active'); // حالة الطلب
            $table->text('cancel_reason')->nullable(); // سبب الإلغاء أو التعديل
            $table->timestamp('cancelled_at')->nullable(); // وقت الإلغاء
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blood_requests');
    }
};
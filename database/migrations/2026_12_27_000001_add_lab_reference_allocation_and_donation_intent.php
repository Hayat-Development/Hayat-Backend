<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voluntary_requests', function (Blueprint $table): void {
            $table->boolean('wants_to_donate')->default(false);
        });

        Schema::table('blood_type_results', function (Blueprint $table): void {
            $table->unsignedInteger('generated_lab_number')->nullable()->unique();
            $table->string('submission_key', 64)->nullable();
            $table->unique(['bank_id', 'donor_id', 'submission_key'], 'blood_type_result_submission_unique');
        });
    }

    public function down(): void
    {
        Schema::table('blood_type_results', function (Blueprint $table): void {
            $table->dropUnique('blood_type_result_submission_unique');
            $table->dropUnique(['generated_lab_number']);
            $table->dropColumn(['generated_lab_number', 'submission_key']);
        });

        Schema::table('voluntary_requests', function (Blueprint $table): void {
            $table->dropColumn('wants_to_donate');
        });
    }
};

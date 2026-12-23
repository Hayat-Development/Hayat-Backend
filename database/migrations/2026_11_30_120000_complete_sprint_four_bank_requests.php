<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blood_banks', function (Blueprint $table): void {
            $table->string('city', 100)->nullable();
            $table->string('area', 100)->nullable();
        });
        foreach (config('hayat_locations') as $city => $areas) {
            foreach ($areas as $area) {
                DB::table('blood_banks')->whereIn('region', [$city.'، '.$area, $city.', '.$area])
                    ->update(['city' => $city, 'area' => $area]);
            }
        }
        Schema::table('donor_profiles', fn (Blueprint $table) => $table->timestamp('donation_history_verified_at')->nullable());
        Schema::table('blood_requests', function (Blueprint $table): void {
            $table->dropForeign(['bank_id']);
            $table->unsignedBigInteger('bank_id')->nullable()->change();
            $table->foreign('bank_id')->references('id')->on('blood_banks')->nullOnDelete();
            $table->string('bank_name')->nullable();
            $table->string('bank_city', 100)->nullable();
            $table->string('bank_area', 100)->nullable();
            $table->index(['bank_id', 'status', 'created_at']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Rollback would discard location and donation history verification data.');
    }
};

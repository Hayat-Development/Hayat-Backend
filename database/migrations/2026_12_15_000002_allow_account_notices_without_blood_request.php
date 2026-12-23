<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('blood_request_notices', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('blood_request_notices')->whereNull('request_id')->delete();
        Schema::table('blood_request_notices', function (Blueprint $table): void {
            $table->unsignedBigInteger('request_id')->nullable(false)->change();
        });
    }
};

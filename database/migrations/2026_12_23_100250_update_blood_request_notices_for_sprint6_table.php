<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('blood_request_notices')) {
            return;
        }

        Schema::table('blood_request_notices', function (Blueprint $table) {
            if (! Schema::hasColumn('blood_request_notices', 'voluntary_request_id')) {
                $table->foreignId('voluntary_request_id')
                    ->nullable()
                    ->constrained('voluntary_requests')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('blood_request_notices', 'response_id')) {
                $table->unsignedBigInteger('response_id')->nullable()->index();
            }

        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('blood_request_notices')) {
            return;
        }

        Schema::table('blood_request_notices', function (Blueprint $table) {

            if (Schema::hasColumn('blood_request_notices', 'response_id')) {
                $table->dropIndex(['response_id']);
                $table->dropColumn('response_id');
            }

            if (Schema::hasColumn('blood_request_notices', 'voluntary_request_id')) {
                $table->dropConstrainedForeignId('voluntary_request_id');
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $owners = ['donor_id' => 'users', 'bank_id' => 'blood_banks'];
        foreach ([
            'voluntary_requests' => $owners,
            'appointments' => $owners,
            'blood_type_results' => $owners + ['verified_by' => 'users'],
            'audit_logs' => ['user_id' => 'users'],
        ] as $table => $columns) {
            Schema::table($table, function (Blueprint $schema) use ($columns) {
                foreach ($columns as $column => $target) {
                    $schema->dropForeign([$column]);
                    $schema->unsignedBigInteger($column)->nullable()->change();
                    $schema->foreign($column)->references('id')->on($target)->nullOnDelete();
                }
            });
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('voluntary_requests', function (Blueprint $table) {
                $table->unsignedBigInteger('active_donor_id')
                    ->storedAs("CASE WHEN status IN ('pending','accepted') THEN donor_id END")->unique();
            });
        } else {
            DB::statement("CREATE UNIQUE INDEX voluntary_active_donor ON voluntary_requests (donor_id)
                WHERE status IN ('pending','accepted')");
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('voluntary_requests', 'active_donor_id')) {
            Schema::table('voluntary_requests', fn (Blueprint $table) => $table->dropColumn('active_donor_id'));
        } else {
            DB::statement('DROP INDEX voluntary_active_donor');
        }
        // Keep historical records nullable. Restoring cascades would destroy audit history.
    }
};

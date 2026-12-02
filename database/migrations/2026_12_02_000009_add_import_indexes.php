<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('geofence_logs', 'employee_name')) {
            Schema::table('geofence_logs', function (Blueprint $table) {
                $table->string('employee_name')->nullable()->after('employee_id');
                $table->string('department')->nullable()->after('employee_name');
                $table->string('branch')->nullable()->after('department');
            });
        }

        Schema::table('geofence_logs', function (Blueprint $table) {
            $table->index(['employee_id', 'logged_at', 'expected_action'], 'geofence_employee_time_action_idx');
        });
    }

    public function down(): void
    {
        Schema::table('geofence_logs', function (Blueprint $table) {
            $table->dropIndex('geofence_employee_time_action_idx');
        });
    }
};

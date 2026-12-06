<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attendance_daily_facts', 'face_score')) {
            Schema::table('attendance_daily_facts', function (Blueprint $table): void {
                $table->decimal('face_score', 5, 2)->nullable()->after('check_out_at');
            });
        }

        $indexes = [
            'attendances' => [
                ['columns' => ['employee_id', 'attendance_date', 'action'], 'name' => 'attendances_employee_date_action_idx'],
            ],
            'attendance_requests' => [
                ['columns' => ['status', 'submitted_at'], 'name' => 'attrequests_status_submittedat_idx'],
            ],
            'geofence_logs' => [
                ['columns' => ['logged_at'], 'name' => 'geofence_logs_logged_at_idx'],
            ],
            'notifications' => [
                ['columns' => ['user_id', 'created_at'], 'name' => 'notifications_user_created_idx'],
            ],
        ];

        foreach ($indexes as $tableName => $tableIndexes) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName, $tableIndexes): void {
                foreach ($tableIndexes as $index) {
                    if (! Schema::hasIndex($tableName, $index['name'])) {
                        $table->index($index['columns'], $index['name']);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach ([
            'attendances' => 'attendances_employee_date_action_idx',
            'attendance_requests' => 'attrequests_status_submittedat_idx',
            'geofence_logs' => 'geofence_logs_logged_at_idx',
            'notifications' => 'notifications_user_created_idx',
        ] as $tableName => $indexName) {
            if (Schema::hasIndex($tableName, $indexName)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropIndex($indexName));
            }
        }

        if (Schema::hasColumn('attendance_daily_facts', 'face_score')) {
            Schema::table('attendance_daily_facts', fn (Blueprint $table) => $table->dropColumn('face_score'));
        }
    }
};

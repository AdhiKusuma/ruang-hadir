<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Performance indexes added for the 1500-employee concurrent load scenario.
 *
 *  1. notifications(user_id, read_at)   — accelerates unread-count queries
 *  2. users(active, role)               — covers the common "find all active employees" query
 *  3. attendance_requests(employee_id, submitted_at) — covers the dashboard "latest 10 requests" sort
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            // WHERE user_id = ? AND read_at IS NULL   (unread count)
            $table->index(['user_id', 'read_at'], 'notifications_user_read_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            // WHERE active = 1 AND role = 'employee'  (mass delivery of announcements)
            if (! $this->indexExists('users', 'users_active_role_idx')) {
                $table->index(['active', 'role'], 'users_active_role_idx');
            }
        });

        Schema::table('attendance_requests', function (Blueprint $table) {
            // ORDER BY submitted_at DESC + visibleTo(user) → employee_id filter
            if (! $this->indexExists('attendance_requests', 'attrequests_empid_submittedat_idx')) {
                $table->index(['employee_id', 'submitted_at'], 'attrequests_empid_submittedat_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex('notifications_user_read_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_active_role_idx');
        });

        Schema::table('attendance_requests', function (Blueprint $table) {
            $table->dropIndex('attrequests_empid_submittedat_idx');
        });
    }

    private function indexExists(string $table, string $indexName): bool
    {
        $indexes = \Illuminate\Support\Facades\DB::select(
            "SHOW INDEX FROM `{$table}` WHERE Key_name = ?",
            [$indexName],
        );

        return ! empty($indexes);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('office_id')
                ->nullable()
                ->after('branch')
                ->constrained('offices')
                ->nullOnDelete();
            $table->index(['office_id', 'role', 'active'], 'users_office_role_active_idx');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_office_role_active_idx');
            $table->dropConstrainedForeignId('office_id');
        });
    }
};

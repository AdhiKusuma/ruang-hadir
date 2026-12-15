<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('admin_scope', 20)->default('ALL')->after('role');
            $table->index(['role', 'admin_scope', 'active'], 'users_admin_scope_idx');
        });

        Schema::create('admin_office_accesses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('office_id')->constrained('offices')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'office_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_office_accesses');

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_admin_scope_idx');
            $table->dropColumn('admin_scope');
        });
    }
};

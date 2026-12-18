<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_office_accesses', function (Blueprint $table) {
            // Existing choices are treated as manual until explicitly managed.
            $table->boolean('simpeg_managed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('employee_office_accesses', function (Blueprint $table) {
            $table->dropColumn('simpeg_managed');
        });
    }
};

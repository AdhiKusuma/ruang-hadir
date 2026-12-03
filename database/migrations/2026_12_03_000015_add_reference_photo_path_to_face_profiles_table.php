<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('face_profiles', function (Blueprint $table) {
            $table->string('reference_photo_path')->nullable()->after('embedding');
        });
    }

    public function down(): void
    {
        Schema::table('face_profiles', function (Blueprint $table) {
            $table->dropColumn('reference_photo_path');
        });
    }
};

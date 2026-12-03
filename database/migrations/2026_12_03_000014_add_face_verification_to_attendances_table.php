<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->decimal('face_score', 5, 2)->nullable()->after('geofence_status');
            $table->dateTime('face_verified_at')->nullable()->after('face_score');
            $table->string('face_model_version', 80)->nullable()->after('face_verified_at');

            $table->index('face_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->dropIndex(['face_verified_at']);
            $table->dropColumn(['face_score', 'face_verified_at', 'face_model_version']);
        });
    }
};

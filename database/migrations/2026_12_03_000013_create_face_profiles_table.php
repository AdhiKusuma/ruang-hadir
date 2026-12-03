<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('face_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // Kept for backwards compatibility with the first descriptor-based implementation.
            $table->text('embedding');
            $table->string('model_version', 80);
            $table->dateTime('consent_at');
            $table->dateTime('enrolled_at');
            $table->dateTime('last_verified_at')->nullable();
            $table->decimal('last_match_score', 5, 2)->nullable();
            $table->unsignedInteger('verification_count')->default(0);
            $table->timestamps();

            $table->index('last_verified_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('face_profiles');
    }
};

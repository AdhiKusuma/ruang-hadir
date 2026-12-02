<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geofence_logs', function (Blueprint $table) {
            $table->id();
            $table->dateTime('logged_at');
            $table->string('employee_id', 80)->index();
            $table->string('employee_name')->nullable();
            $table->string('department')->nullable();
            $table->string('branch')->nullable();
            $table->string('expected_action', 20);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_m', 10, 2)->nullable();
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
            $table->string('office_name')->nullable();
            $table->decimal('distance_m', 10, 2)->nullable();
            $table->unsignedInteger('radius_m')->nullable();
            $table->string('status', 30);
            $table->string('source', 80)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('geofence_logs');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendances', function (Blueprint $table) {
            $table->id();
            $table->date('attendance_date');
            $table->dateTime('logged_at');
            $table->string('employee_id', 80);
            $table->string('employee_name');
            $table->string('department')->nullable();
            $table->string('action', 20);
            $table->text('note')->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('accuracy_m', 10, 2)->nullable();
            $table->string('source', 80)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('attendance_status', 30)->nullable();
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('distance_m', 10, 2)->nullable();
            $table->string('geofence_status', 30)->nullable();
            $table->timestamps();

            $table->unique(['attendance_date', 'employee_id', 'action'], 'attendance_unique_day_employee_action');
            $table->index(['attendance_date', 'employee_id']);
            $table->index(['source', 'attendance_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendances');
    }
};

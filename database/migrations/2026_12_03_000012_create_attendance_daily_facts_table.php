<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_daily_facts', function (Blueprint $table) {
            $table->id();
            $table->date('attendance_date');
            $table->string('employee_id', 80);
            $table->string('employee_name');
            $table->string('department')->nullable();
            $table->string('branch')->nullable();
            $table->boolean('employee_active')->default(true);
            $table->unsignedBigInteger('office_id')->nullable();
            $table->string('office_name')->nullable();
            $table->string('work_status', 20)->default('ABSENT');
            $table->string('arrival_status', 20)->default('NONE');
            $table->string('request_type', 30)->nullable();
            $table->dateTime('check_in_at')->nullable();
            $table->dateTime('check_out_at')->nullable();
            $table->unsignedInteger('late_minutes')->default(0);
            $table->unsignedInteger('worked_minutes')->nullable();
            $table->timestamps();

            $table->unique(['attendance_date', 'employee_id'], 'attendance_daily_fact_date_employee_unique');
            $table->index(['attendance_date', 'work_status'], 'attendance_daily_fact_date_status_idx');
            $table->index(['attendance_date', 'arrival_status'], 'attendance_daily_fact_date_arrival_idx');
            $table->index(['attendance_date', 'department'], 'attendance_daily_fact_date_department_idx');
            $table->index(['attendance_date', 'branch'], 'attendance_daily_fact_date_branch_idx');
            $table->index(['attendance_date', 'employee_active'], 'attendance_daily_fact_date_active_idx');
            $table->index(['employee_id', 'attendance_date'], 'attendance_daily_fact_employee_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_daily_facts');
    }
};

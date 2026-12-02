<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_requests', function (Blueprint $table) {
            $table->id();
            // Spreadsheet lama memakai ID seperti REQ-ABC123, bukan UUID RFC.
            // String tetap menerima UUID baru sekaligus ID lama saat migrasi.
            $table->string('request_id', 80)->unique();
            $table->dateTime('submitted_at');
            $table->date('attendance_date');
            $table->string('employee_id', 80)->index();
            $table->string('employee_name');
            $table->string('department')->nullable();
            $table->string('request_type', 30);
            $table->string('correction_action', 20)->nullable();
            $table->time('correction_time_in')->nullable();
            $table->time('correction_time_out')->nullable();
            $table->text('reason')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('status', 20)->default('PENDING')->index();
            $table->text('admin_note')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['attendance_date', 'request_type', 'status']);
            $table->index(['submitted_at', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_requests');
    }
};

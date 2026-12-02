<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pin_reset_requests', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 80)->unique();
            $table->dateTime('created_at_source')->nullable();
            $table->string('employee_id', 80)->index();
            $table->string('employee_name');
            $table->string('department')->nullable();
            $table->string('email')->nullable();
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('PENDING')->index();
            $table->text('admin_note')->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->string('reviewed_by')->nullable();
            $table->string('attachment_name')->nullable();
            $table->text('attachment_url')->nullable();
            $table->string('attachment_file_id')->nullable();
            $table->string('notification_status')->nullable();
            $table->timestamps();

            $table->index(['created_at_source', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pin_reset_requests');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('weekday')->unique();
            $table->string('label', 30);
            $table->time('clock_in')->nullable();
            $table->time('clock_out')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        DB::table('work_schedules')->insert([
            ['weekday' => 1, 'label' => 'Senin', 'clock_in' => '07:45:00', 'clock_out' => '16:00:00', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['weekday' => 2, 'label' => 'Selasa', 'clock_in' => '07:45:00', 'clock_out' => '16:00:00', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['weekday' => 3, 'label' => 'Rabu', 'clock_in' => '07:45:00', 'clock_out' => '16:00:00', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['weekday' => 4, 'label' => 'Kamis', 'clock_in' => '07:45:00', 'clock_out' => '16:00:00', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['weekday' => 5, 'label' => 'Jumat', 'clock_in' => '07:45:00', 'clock_out' => '16:00:00', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['weekday' => 6, 'label' => 'Sabtu', 'clock_in' => '07:45:00', 'clock_out' => '12:00:00', 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['weekday' => 7, 'label' => 'Minggu', 'clock_in' => null, 'clock_out' => null, 'active' => false, 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::create('holidays', function (Blueprint $table) {
            $table->id();
            $table->date('holiday_date')->unique();
            $table->string('name');
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name')->unique();
            $table->unsignedSmallInteger('annual_days')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
        DB::table('leave_types')->insert([
            ['code' => 'SAKIT', 'name' => 'Izin sakit', 'annual_days' => null, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'CUTI', 'name' => 'Cuti', 'annual_days' => 12, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
            ['code' => 'DINAS_LUAR', 'name' => 'Dinas luar', 'annual_days' => null, 'active' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 40);
            $table->string('route_name')->nullable();
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->string('description');
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();

            $table->index(['action', 'created_at']);
            $table->index(['auditable_type', 'auditable_id']);
        });

        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('original_name');
            $table->string('file_path');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->foreignId('office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->foreignId('office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('active')->default(true);
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('leave_types');
        Schema::dropIfExists('holidays');
        Schema::dropIfExists('work_schedules');
    }
};

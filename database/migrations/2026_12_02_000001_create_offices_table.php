<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offices', function (Blueprint $table) {
            $table->id();
            $table->string('branch_code', 40)->nullable()->index();
            $table->string('branch_name')->nullable()->index();
            $table->string('office_type', 40)->nullable();
            $table->string('office_name')->index();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->unsignedInteger('radius_m')->default(100);
            $table->boolean('active')->default(true)->index();
            $table->timestamps();

            $table->index(['office_name', 'latitude', 'longitude']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offices');
    }
};

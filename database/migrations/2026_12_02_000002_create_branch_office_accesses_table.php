<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_office_accesses', function (Blueprint $table) {
            $table->id();
            $table->string('branch_label')->index();
            $table->foreignId('office_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['branch_label', 'office_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_office_accesses');
    }
};

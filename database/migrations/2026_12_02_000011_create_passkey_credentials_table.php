<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('passkey_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Credential IDs are stored as base64url text. Keeping the indexed
            // value bounded avoids MySQL/InnoDB key-length failures while still
            // covering the credential IDs produced by browsers.
            $table->string('credential_id', 255)->unique();
            $table->text('public_key');
            $table->string('user_handle', 255)->unique();
            $table->unsignedBigInteger('signature_counter')->default(0);
            $table->string('name', 120)->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('passkey_credentials');
    }
};

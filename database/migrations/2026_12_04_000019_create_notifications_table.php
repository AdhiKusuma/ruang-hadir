<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // 'request' | 'announcement'
            $table->string('kind', 20);
            $table->unsignedBigInteger('source_id');
            $table->string('title');
            $table->text('body');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            // Used to look up and deduplicate by source
            $table->index(['user_id', 'kind', 'source_id']);
            // Used by the pruning command
            $table->index('created_at');
        });

        // The old notification_reads table tracked read-state across two
        // different query sources.  The new notifications table is the single
        // source of truth; drop the old table.
        Schema::dropIfExists('notification_reads');
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');

        Schema::create('notification_reads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->unsignedBigInteger('source_id');
            $table->timestamp('read_at');
            $table->unique(['user_id', 'kind', 'source_id']);
        });
    }
};

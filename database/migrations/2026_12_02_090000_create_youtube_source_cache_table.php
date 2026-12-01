<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Imported link videos kept for a while, so the same video is not downloaded again for the next customer.
        Schema::create('youtube_source_cache', function (Blueprint $table): void {
            $table->id();
            $table->string('source_key', 160);
            $table->unsignedSmallInteger('height');
            $table->string('path', 300);
            $table->unsignedBigInteger('bytes');
            $table->string('title', 300)->nullable();
            $table->decimal('duration', 10, 3)->default(0);
            $table->unsignedInteger('hits')->default(0);
            $table->timestamp('last_used_at');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->unique(['source_key', 'height']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('youtube_source_cache');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Videos a customer saved in the Media Library, with their to-do status.
        Schema::create('media_library_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 10);
            $table->string('video_id', 120);
            $table->string('title', 300);
            $table->string('channel', 200)->nullable();
            $table->string('thumbnail', 500)->nullable();
            $table->unsignedInteger('duration')->default(0);
            $table->string('license', 20)->default('standard');
            $table->string('status', 12)->default('todo');
            $table->string('note', 500)->nullable();
            $table->uuid('media_project_id')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'source', 'video_id']);
            $table->index(['user_id', 'status']);
        });

        // Admin curation: tabs and keywords, channels, Editor's Picks, hidden items and the YouTube key.
        Schema::create('media_library_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('revision')->default(0);
            $table->json('configuration');
            $table->text('youtube_key')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_library_settings');
        Schema::dropIfExists('media_library_items');
    }
};

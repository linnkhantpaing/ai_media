<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A customer's own logo, channel name and outro card, added to their exported videos.
        Schema::create('brand_kits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('logo_path', 300)->nullable();
            $table->unsignedBigInteger('logo_profile_id')->nullable();
            $table->unsignedInteger('logo_width')->nullable();
            $table->unsignedInteger('logo_height')->nullable();
            $table->unsignedInteger('logo_bytes')->nullable();
            $table->string('handle', 40)->nullable();
            $table->string('outro_text', 80)->nullable();
            $table->json('defaults')->nullable();
            $table->timestamps();
        });

        // Background music the admin uploads for customers to put under their videos.
        Schema::create('music_tracks', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 80);
            $table->string('mood', 20)->default('calm');
            $table->string('path', 300);
            $table->unsignedBigInteger('profile_id')->nullable();
            $table->unsignedBigInteger('bytes');
            $table->decimal('duration', 10, 3);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['active', 'sort']);
        });

        // Ready-to-copy post captions for the latest export of a project.
        Schema::create('media_post_kits', function (Blueprint $table): void {
            $table->id();
            $table->uuid('media_project_id')->unique();
            $table->uuid('media_run_id')->nullable();
            $table->string('status', 20)->default('queued');
            $table->string('language', 8);
            $table->json('result')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->unsignedSmallInteger('regenerations')->default(0);
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
            $table->foreign('media_project_id')->references('id')->on('media_projects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_post_kits');
        Schema::dropIfExists('music_tracks');
        Schema::dropIfExists('brand_kits');
    }
};

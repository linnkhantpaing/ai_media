<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Button labels on the animated end card (empty = "Like" / "Follow" in the customer's language).
        Schema::table('brand_kits', function (Blueprint $table): void {
            $table->string('like_label', 24)->nullable()->after('outro_text');
            $table->string('follow_label', 24)->nullable()->after('like_label');
        });
    }

    public function down(): void
    {
        Schema::table('brand_kits', function (Blueprint $table): void {
            $table->dropColumn(['like_label', 'follow_label']);
        });
    }
};

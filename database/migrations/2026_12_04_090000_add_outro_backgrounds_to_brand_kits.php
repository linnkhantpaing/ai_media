<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // End card background images the customer uploaded (up to 6).
        Schema::table('brand_kits', function (Blueprint $table): void {
            $table->json('outro_backgrounds')->nullable()->after('follow_label');
        });
    }

    public function down(): void
    {
        Schema::table('brand_kits', function (Blueprint $table): void {
            $table->dropColumn('outro_backgrounds');
        });
    }
};

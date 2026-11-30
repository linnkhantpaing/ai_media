<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Running costs Admin enters for the Profit & Loss report (server, domain, mail, marketing,
        // salary, other). Monthly costs count in every month from starts_on to ends_on; one-time
        // costs count in the month of starts_on.
        Schema::create('business_expenses', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('category', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3);
            $table->string('recurrence', 10);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['starts_on', 'ends_on']);
        });

        // Partners and how the profit is shared (one row, versioned like the AI cost prices).
        Schema::create('profit_share_settings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('revision')->default(0);
            $table->json('configuration');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Money a partner took out of the profit (always MMK).
        Schema::create('partner_payouts', function (Blueprint $table): void {
            $table->id();
            $table->string('partner_id', 40);
            $table->string('partner_name', 120);
            $table->unsignedBigInteger('amount_minor');
            $table->date('paid_on');
            $table->string('note', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['partner_id', 'paid_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_payouts');
        Schema::dropIfExists('profit_share_settings');
        Schema::dropIfExists('business_expenses');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The stock ledger: one row for every change to an item's count, written by
 * App\Services\StockLedger. Each row says how much moved, the count before
 * and after, why, who did it, and what caused it (a request, walk-in,
 * donation, replacement, count or manual adjustment).
 *
 * Plain columns, so it runs on PostgreSQL, MySQL and SQLite. Guarded.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_movements')) return;

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
            $table->string('item_name');
            $table->string('type', 40);
            $table->integer('change');
            $table->integer('quantity_before');
            $table->integer('quantity_after');
            $table->integer('donations_before')->default(0);
            $table->integer('donations_after')->default(0);
            $table->integer('shortfall')->default(0);
            $table->text('reason')->nullable();
            $table->string('source_type', 40)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->string('source_label')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->timestamp('created_at');

            $table->index(['item_id', 'created_at']);
            $table->index('created_at');
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};

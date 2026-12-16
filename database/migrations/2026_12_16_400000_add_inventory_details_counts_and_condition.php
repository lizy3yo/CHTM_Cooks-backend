<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Part 2 of the inventory review:
 *  - item details: reorder level, storage location, unit, item code,
 *    acquisition date, supplier;
 *  - condition: units under repair and units written off;
 *  - physical counts: a count sheet a custodian submits and someone approves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            if (!Schema::hasColumn('inventory_items', 'reorder_level')) {
                $table->unsignedInteger('reorder_level')->nullable();
            }
            if (!Schema::hasColumn('inventory_items', 'location')) {
                $table->string('location', 120)->nullable();
            }
            if (!Schema::hasColumn('inventory_items', 'unit')) {
                $table->string('unit', 30)->nullable();
            }
            if (!Schema::hasColumn('inventory_items', 'item_code')) {
                $table->string('item_code', 40)->nullable()->unique();
            }
            if (!Schema::hasColumn('inventory_items', 'acquired_at')) {
                $table->date('acquired_at')->nullable();
            }
            if (!Schema::hasColumn('inventory_items', 'supplier')) {
                $table->string('supplier', 160)->nullable();
            }
            if (!Schema::hasColumn('inventory_items', 'under_repair')) {
                $table->unsignedInteger('under_repair')->default(0);
            }
            if (!Schema::hasColumn('inventory_items', 'disposed')) {
                $table->unsignedInteger('disposed')->default(0);
            }
            if (!Schema::hasColumn('inventory_items', 'low_stock_alerted_at')) {
                $table->timestamp('low_stock_alerted_at')->nullable();
            }
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            if (!Schema::hasColumn('stock_movements', 'repair_before')) {
                $table->integer('repair_before')->nullable();
                $table->integer('repair_after')->nullable();
            }
        });

        if (!Schema::hasTable('stock_counts')) {
            Schema::create('stock_counts', function (Blueprint $table) {
                $table->id();
                $table->string('reference', 30)->unique();
                // submitted → approved | rejected
                $table->string('status', 20)->default('submitted');
                $table->string('scope_label')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('counted_by_name')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('reviewed_by_name')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_note')->nullable();
                $table->timestamps();
                $table->index(['status', 'created_at']);
            });
        }

        if (!Schema::hasTable('stock_count_lines')) {
            Schema::create('stock_count_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('stock_count_id')->constrained('stock_counts')->cascadeOnDelete();
                $table->foreignId('item_id')->nullable()->constrained('inventory_items')->nullOnDelete();
                $table->string('item_name');
                $table->string('location', 120)->nullable();
                // On the shelf according to the system when the count was taken.
                $table->integer('expected');
                $table->integer('counted');
                $table->string('reason')->nullable();
                // What the approval actually changed (can differ when stock
                // moved between the count and the approval).
                $table->integer('applied')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');

        Schema::table('stock_movements', function (Blueprint $table) {
            foreach (['repair_before', 'repair_after'] as $col) {
                if (Schema::hasColumn('stock_movements', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        if (Schema::hasColumn('inventory_items', 'item_code')) {
            Schema::table('inventory_items', function (Blueprint $table) {
                $table->dropUnique(['item_code']);
            });
        }
        Schema::table('inventory_items', function (Blueprint $table) {
            foreach (['reorder_level', 'location', 'unit', 'item_code', 'acquired_at', 'supplier', 'under_repair', 'disposed', 'low_stock_alerted_at'] as $col) {
                if (Schema::hasColumn('inventory_items', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};

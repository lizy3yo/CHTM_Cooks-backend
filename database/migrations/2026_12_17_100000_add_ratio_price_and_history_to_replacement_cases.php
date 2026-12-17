<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Replacement cases: the ratio (pieces brought back for each piece lost or
 * broken), the equipment's price when the case opened, and a history of every
 * step (opened, ratio or price changed, pinged, pieces received) naming who
 * did it. Cases opened before this keep ratio 1, which is what they asked for.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('replacement_obligations', function (Blueprint $table) {
            if (!Schema::hasColumn('replacement_obligations', 'ratio')) {
                $table->unsignedSmallInteger('ratio')->default(1)->after('quantity');
            }
            if (!Schema::hasColumn('replacement_obligations', 'unit_price')) {
                $table->decimal('unit_price', 10, 2)->nullable()->after('ratio');
            }
        });

        if (!Schema::hasTable('replacement_obligation_events')) {
            Schema::create('replacement_obligation_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('obligation_id')->constrained('replacement_obligations')->cascadeOnDelete();
                // opened | ratio | price | ping | received | due_date
                $table->string('type', 20);
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_name')->nullable();
                $table->string('actor_role', 20)->nullable();
                $table->integer('quantity')->nullable();
                $table->decimal('unit_price', 10, 2)->nullable();
                $table->decimal('total_value', 12, 2)->nullable();
                $table->string('old_value')->nullable();
                $table->string('new_value')->nullable();
                $table->text('note')->nullable();
                $table->string('reference', 40)->nullable();
                $table->string('photo_url', 500)->nullable();
                $table->timestamp('created_at');

                $table->index(['obligation_id', 'created_at']);
                $table->index(['type', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('replacement_obligation_events');
        Schema::table('replacement_obligations', function (Blueprint $table) {
            if (Schema::hasColumn('replacement_obligations', 'unit_price')) {
                $table->dropColumn('unit_price');
            }
            if (Schema::hasColumn('replacement_obligations', 'ratio')) {
                $table->dropColumn('ratio');
            }
        });
    }
};

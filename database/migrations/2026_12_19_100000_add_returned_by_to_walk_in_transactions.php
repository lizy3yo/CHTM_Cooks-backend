<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who processed a walk-in's return. Nullable: older returns never saved it,
 * and the record stays if that account is later removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('walk_in_transactions', 'returned_by')) {
            return;
        }
        Schema::table('walk_in_transactions', function (Blueprint $table) {
            $table->foreignId('returned_by')->nullable()->after('returned_at')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('walk_in_transactions', 'returned_by')) {
            return;
        }
        Schema::table('walk_in_transactions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('returned_by');
        });
    }
};

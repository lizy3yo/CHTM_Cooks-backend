<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Walk-ins returned damaged or missing open replacement cases, like requests:
 *
 * - replacement_obligations.walk_in_transaction_id links a case to its walk-in;
 *   borrow_request_id and student_id become optional (a walk-in guest has no
 *   account), and borrower_name keeps who borrowed it.
 * - walk_in_transactions.status gains 'resolved': every piece owed came back.
 *
 * PostgreSQL keeps enum() as a varchar with a CHECK constraint that ->change()
 * cannot alter, so each driver widens it its own way. Every step is
 * idempotent so a partial run can be retried.
 */
return new class extends Migration
{
    private const WALK_IN_STATUSES = ['borrowed', 'returned', 'missing'];

    public function up(): void
    {
        $pgsql = DB::connection()->getDriverName() === 'pgsql';

        if ($pgsql) {
            DB::statement('ALTER TABLE replacement_obligations ALTER COLUMN borrow_request_id DROP NOT NULL');
            DB::statement('ALTER TABLE replacement_obligations ALTER COLUMN student_id DROP NOT NULL');
        } else {
            Schema::table('replacement_obligations', function (Blueprint $table) {
                $table->unsignedBigInteger('borrow_request_id')->nullable()->change();
                $table->unsignedBigInteger('student_id')->nullable()->change();
            });
        }

        Schema::table('replacement_obligations', function (Blueprint $table) {
            if (!Schema::hasColumn('replacement_obligations', 'walk_in_transaction_id')) {
                $table->foreignId('walk_in_transaction_id')->nullable()->after('borrow_request_id')
                    ->constrained('walk_in_transactions')->cascadeOnDelete();
            }
            if (!Schema::hasColumn('replacement_obligations', 'borrower_name')) {
                $table->string('borrower_name')->nullable()->after('student_id');
            }
        });

        $this->setWalkInStatuses([...self::WALK_IN_STATUSES, 'resolved'], $pgsql);
    }

    public function down(): void
    {
        $pgsql = DB::connection()->getDriverName() === 'pgsql';

        DB::table('walk_in_transactions')->where('status', 'resolved')->update(['status' => 'missing']);
        $this->setWalkInStatuses(self::WALK_IN_STATUSES, $pgsql);

        // Walk-in cases cannot exist without a request and a student.
        DB::table('replacement_obligations')->whereNotNull('walk_in_transaction_id')->delete();

        Schema::table('replacement_obligations', function (Blueprint $table) {
            if (Schema::hasColumn('replacement_obligations', 'walk_in_transaction_id')) {
                $table->dropConstrainedForeignId('walk_in_transaction_id');
            }
            if (Schema::hasColumn('replacement_obligations', 'borrower_name')) {
                $table->dropColumn('borrower_name');
            }
        });
    }

    private function setWalkInStatuses(array $statuses, bool $pgsql): void
    {
        if ($pgsql) {
            $allowed = implode(', ', array_map(fn ($s) => "'{$s}'", $statuses));
            DB::statement('ALTER TABLE walk_in_transactions DROP CONSTRAINT IF EXISTS walk_in_transactions_status_check');
            DB::statement("ALTER TABLE walk_in_transactions ADD CONSTRAINT walk_in_transactions_status_check CHECK (status IN ({$allowed}))");
            return;
        }

        Schema::table('walk_in_transactions', function (Blueprint $table) use ($statuses) {
            $table->enum('status', $statuses)->default('borrowed')->change();
        });
    }
};

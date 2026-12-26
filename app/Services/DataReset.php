<?php

namespace App\Services;

use App\Models\BorrowRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Clears all activity and keeps the setup: the catalog, users, classes,
 * settings, security logs and the college's own deeds of donation stay.
 *
 * Stock goes back to what it would be if nothing had been borrowed. The
 * custodian's own corrections and real donated units stay in the counts,
 * which become the new starting counts.
 */
class DataReset
{
    /**
     * Cleared tables with the group people know them by, children first.
     * Donations and deeds are handled apart: the college's own ones stay.
     */
    private const CLEARED = [
        'notifications' => 'notifications',
        'student_carts' => 'carts',
        'support_ticket_messages' => null,
        'support_tickets' => 'supportTickets',
        'replacement_obligation_events' => null,
        'replacement_obligations' => 'replacementCases',
        'borrow_request_events' => null,
        'borrow_request_items' => null,
        'borrow_requests' => 'requests',
        'walk_in_transaction_items' => null,
        'walk_in_transactions' => 'walkIns',
        'stock_count_lines' => null,
        'stock_counts' => 'stockCounts',
        'inventory_history' => null,
        'stock_movements' => 'stockHistory',
        'inventory_period_closing_items' => null,
        'inventory_period_closings' => 'monthlyClosings',
        'sample_records' => null,
    ];

    /** Tables a backup can be read from, with the group each belongs to. */
    public const BACKUP_TABLES = [
        'borrow_requests', 'borrow_request_items', 'borrow_request_events',
        'walk_in_transactions', 'walk_in_transaction_items',
        'replacement_obligations', 'replacement_obligation_events',
        'donation_deeds', 'donations',
        'stock_movements', 'inventory_history', 'stock_counts', 'stock_count_lines',
        'inventory_period_closings', 'inventory_period_closing_items',
        'support_tickets', 'support_ticket_messages', 'notifications', 'student_carts',
    ];

    /** Marks left by the samples that existed before the switch (RealDataSeeder). */
    private const OLD_DEEDS = 'DEED-SAMPLE-%';
    private const OLD_LOG_MARK = 'sample-data';
    private const OLD_WALK_INS = ['W-DEMO%', 'W-SAMP0%'];

    /**
     * What a reset would do, without doing it.
     *
     * @return array{cleared: array<string,int>, stock: array<int, array<string,mixed>>}
     */
    public static function preview(): array
    {
        $cleared = [];
        foreach (self::CLEARED as $table => $group) {
            if ($group) {
                $cleared[$group] = DB::table($table)->count();
            }
        }
        $cleared['donations'] = self::clearedDeeds()->count() + self::clearedDonations()->whereNull('deed_id')->count();

        $undo = self::stockEffects();
        $stock = [];
        foreach (DB::table('inventory_items')->whereNull('deleted_at')->orderBy('name')->get() as $item) {
            $to = $undo->restored($item);
            $from = (int) $item->quantity + (int) $item->donations;
            $after = $to['quantity'] + $to['donations'];
            if ($from !== $after) {
                $stock[] = ['itemId' => (string) $item->id, 'name' => $item->name, 'specification' => $item->specification, 'from' => $from, 'to' => $after];
            }
        }

        return ['cleared' => $cleared, 'stock' => $stock];
    }

    /** @return array{cleared: array<string,int>, stock: array<int, array<string,mixed>>} what was done */
    public static function run(User $by): array
    {
        return SampleData::exclusively(function () use ($by) {
            $done = DB::transaction(function () {
                // Locked first, so no pickup or return can slip in between
                // working the counts out and writing them.
                $items = DB::table('inventory_items')->orderBy('id')->lockForUpdate()->get();
                $done = self::preview();
                $undo = self::stockEffects();
                $now = Carbon::now()->toDateTimeString();

                foreach ($items as $item) {
                    $to = $undo->restored($item);
                    DB::table('inventory_items')->where('id', $item->id)->update([
                        'quantity' => $to['quantity'],
                        'donations' => $to['donations'],
                        'eom_count' => $to['quantity'] + $to['donations'] + (int) $item->under_repair,
                        'stock_discrepancy' => 0,
                        'low_stock_alerted_at' => null,
                        'updated_at' => $now,
                    ]);
                }

                foreach (array_keys(self::CLEARED) as $table) {
                    DB::table($table)->delete();
                }
                // Lines first: they decide by the deed they belong to.
                self::clearedDonations()->delete();
                self::clearedDeeds()->delete();

                return $done;
            });

            SystemSettings::put(SystemSettings::DATA, [
                'sampleLoadedAt' => null,
                'sampleLoadedBy' => null,
                'resetAt' => Carbon::now()->toIso8601String(),
                'resetBy' => trim("{$by->first_name} {$by->last_name}"),
            ], $by->id);

            return $done;
        });
    }

    /** One page of a table for the backup file, in id order. */
    public static function backupPage(string $table, int $afterId, int $limit): Collection
    {
        return DB::table($table)->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get();
    }

    /** Samples written before the switch kept track of them. */
    public static function hasOlderSamples(): bool
    {
        return DB::table('donation_deeds')->where('reference', 'like', self::OLD_DEEDS)->exists()
            || self::oldWalkIns()->exists()
            || DB::table('inventory_history')->where('ip_address', self::OLD_LOG_MARK)->exists();
    }

    private static function oldWalkIns()
    {
        return DB::table('walk_in_transactions')->where(function ($q) {
            foreach (self::OLD_WALK_INS as $pattern) {
                $q->orWhere('reference', 'like', $pattern);
            }
        });
    }

    // ── The college's own deeds ─────────────────────────────────────────────

    /** @return string[] references of the real deeds, from the file they were loaded from */
    public static function keptDeedReferences(): array
    {
        $data = json_decode((string) file_get_contents(database_path('seed-data/donations.json')), true);
        $references = array_column($data['deeds'] ?? [], 'reference');
        if (!$references) {
            // Never clear donations without knowing which ones to keep.
            throw new \RuntimeException('The list of real deeds of donation could not be read.');
        }
        return $references;
    }

    private static function clearedDeeds()
    {
        return DB::table('donation_deeds')->whereNotIn('reference', self::keptDeedReferences());
    }

    private static function clearedDonations()
    {
        $kept = DB::table('donation_deeds')->whereIn('reference', self::keptDeedReferences())->pluck('id');
        return DB::table('donations')->where(fn ($q) => $q->whereNull('deed_id')->orWhereNotIn('deed_id', $kept));
    }

    // ── Stock ───────────────────────────────────────────────────────────────

    /**
     * What borrowing and samples did to the counts.
     *
     * The stock ledger answers for everything it recorded. Loans from before
     * the ledger existed (16 December 2026) have no pickup row, so theirs is
     * worked out from the request itself.
     */
    private static function stockEffects(): StockUndo
    {
        $undo = new StockUndo();

        // Samples: their loans are covered below with everyone else's, so
        // only their donations and corrections are added here.
        $records = SampleData::records();
        $undo->addMovements(SampleData::movements([
            'donations' => $records['donations'],
            'stock_movements' => $records['stock_movements'] ?? [],
        ]));
        self::addOlderSamples($undo);

        // Report samples loaded by the old local script never changed a count.
        $displayOnly = DB::table('borrow_request_events')->whereJsonContains('metadata->sample', true)
            ->distinct()->pluck('borrow_request_id')->map(fn ($id) => (int) $id)->flip();

        self::addRequests($undo, $displayOnly);
        self::addReplacements($undo, $displayOnly);
        self::addWalkIns($undo);
        $undo->addMovements(DB::table('stock_movements')->whereIn('type', ['confidential_out', 'confidential_return'])->get());

        return $undo;
    }

    private static function addRequests(StockUndo $undo, Collection $displayOnly): void
    {
        $moves = DB::table('stock_movements')->where('source_type', 'borrow_request')->get()
            ->reject(fn ($m) => $displayOnly->has((int) $m->source_id));
        $recorded = $moves->where('type', 'pickup')->pluck('source_id')->map(fn ($id) => (int) $id)->flip();
        $undo->addMovements($moves->filter(fn ($m) => $recorded->has((int) $m->source_id)));

        $older = DB::table('borrow_requests')->whereNotNull('picked_up_at')->get(['id', 'status'])
            ->reject(fn ($r) => $recorded->has($r->id) || $displayOnly->has($r->id))
            ->keyBy('id');
        foreach (StockUndo::whereInChunks('borrow_request_items', 'borrow_request_id', $older->keys()->all()) as $line) {
            $undo->add((int) $line->item_id, self::netOfOlderLoan($line, $older[$line->borrow_request_id]->status));
        }
    }

    /** Units a pre-ledger request line left off the shelf (negative) or added to it. */
    private static function netOfOlderLoan(object $line, string $status): int
    {
        if (in_array($status, BorrowRequest::OUT_STATUSES, true) || $line->inspection_status === null) {
            // Still out, or marked missing without a return check. A finished
            // request with no check on record came back whole.
            return in_array($status, ['returned', 'resolved'], true) ? 0 : -(int) $line->quantity;
        }
        $lost = $line->damaged_quantity !== null || $line->missing_quantity !== null
            ? (int) $line->damaged_quantity + (int) $line->missing_quantity
            : ($line->inspection_status === 'good' ? 0 : (int) ($line->replacement_quantity ?? $line->quantity));
        return (int) $line->over_returned_quantity - $lost;
    }

    private static function addReplacements(StockUndo $undo, Collection $displayOnly): void
    {
        $cases = DB::table('replacement_obligations')->get()
            ->reject(fn ($o) => $o->borrow_request_id && $displayOnly->has((int) $o->borrow_request_id))
            ->keyBy('id');
        $moves = DB::table('stock_movements')->where('source_type', 'replacement')->get()
            ->filter(fn ($m) => $cases->has((int) $m->source_id));
        $undo->addMovements($moves);

        $recorded = $moves->pluck('source_id')->map(fn ($id) => (int) $id)->flip();
        foreach ($cases as $case) {
            if (!$recorded->has($case->id)) {
                $undo->add((int) $case->item_id, (int) $case->amount_paid + (int) $case->surplus_quantity);
            }
        }
    }

    private static function addWalkIns(StockUndo $undo): void
    {
        $moves = DB::table('stock_movements')->where('source_type', 'walk_in')->get();
        $recorded = $moves->where('type', 'walk_in_out')->pluck('source_id')->map(fn ($id) => (int) $id)->flip();
        $undo->addMovements($moves->filter(fn ($m) => $recorded->has((int) $m->source_id)));

        // The old sample walk-ins were written without taking any stock, but
        // returning one through the app put its units on the shelf.
        $old = self::oldWalkIns()->pluck('id')->map(fn ($id) => (int) $id)->flip();
        $undo->addMovements($moves->filter(fn ($m) => !$recorded->has((int) $m->source_id) && $old->has((int) $m->source_id)));

        $older = DB::table('walk_in_transactions')->get(['id', 'status'])
            ->reject(fn ($w) => $recorded->has($w->id) || $old->has($w->id))
            ->keyBy('id');
        foreach (StockUndo::whereInChunks('walk_in_transaction_items', 'walk_in_transaction_id', $older->keys()->all()) as $line) {
            $lost = match (true) {
                $older[$line->walk_in_transaction_id]->status === 'borrowed' => (int) $line->quantity,
                in_array($line->inspection_status, ['damaged', 'missing'], true) => (int) ($line->replacement_quantity ?? $line->quantity),
                default => 0,
            };
            $undo->add($line->item_id ? (int) $line->item_id : null, (int) $line->additional_returned - $lost);
        }
    }

    /** Sample deeds and corrections the old seeder added straight to the counts. */
    private static function addOlderSamples(StockUndo $undo): void
    {
        $deeds = DB::table('donation_deeds')->where('reference', 'like', self::OLD_DEEDS)->pluck('id');
        foreach (DB::table('donations')->whereIn('deed_id', $deeds)->get() as $line) {
            $undo->add($line->inventory_item_id ? (int) $line->inventory_item_id : null, 0, (int) $line->quantity);
        }
        foreach (DB::table('inventory_history')->where('ip_address', self::OLD_LOG_MARK)->get() as $log) {
            foreach (json_decode($log->changes ?? '[]', true) ?: [] as $c) {
                $undo->add((int) $log->entity_id, (int) ($c['newValue'] ?? 0) - (int) ($c['oldValue'] ?? 0));
            }
        }
    }
}

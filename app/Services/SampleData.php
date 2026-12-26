<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The sample data switch. On writes a set of realistic activity
 * (SampleDataBuilder) and remembers every record in `sample_records`; off
 * removes those records, whatever was done to them since, and takes back
 * what they did to the stock counts. Real records are never touched.
 */
class SampleData
{
    /** Held while samples are added or removed, or activity is reset. */
    public const LOCK = 'system-data:change';
    private const LOCK_SECONDS = 180;

    public static function isOn(): bool
    {
        return DB::table('sample_records')->exists();
    }

    /** @return array<string, mixed> */
    public static function status(): array
    {
        $on = self::isOn();
        $info = SystemSettings::get(SystemSettings::DATA)['value'];
        $counts = DB::table('sample_records')->selectRaw('record_type, COUNT(*) as n')->groupBy('record_type')->pluck('n', 'record_type');

        return [
            'on' => $on,
            'loadedAt' => $on ? $info['sampleLoadedAt'] : null,
            'loadedBy' => $on ? $info['sampleLoadedBy'] : null,
            'counts' => [
                'requests' => (int) ($counts['borrow_requests'] ?? 0),
                'walkIns' => (int) ($counts['walk_in_transactions'] ?? 0),
                'cases' => (int) ($counts['replacement_obligations'] ?? 0),
                'deeds' => (int) ($counts['donation_deeds'] ?? 0),
            ],
            // Samples from before the switch existed; only a reset clears them.
            'hasOlderSamples' => DataReset::hasOlderSamples(),
            'resetAt' => $info['resetAt'],
            'resetBy' => $info['resetBy'],
        ];
    }

    /** @throws \DomainException when samples are already on or cannot be built */
    public static function load(User $by): void
    {
        self::exclusively(function () use ($by) {
            if (self::isOn()) {
                throw new \DomainException('Sample data is already on.');
            }

            // Last month must be closed first, or closing it later would
            // count the samples as part of this month's starting count.
            InventoryVariance::closeDue($by);

            DB::transaction(function () {
                $written = (new SampleDataBuilder())->build();

                $now = Carbon::now()->toDateTimeString();
                foreach ($written as $type => $ids) {
                    foreach (array_chunk($ids, 300) as $chunk) {
                        DB::table('sample_records')->insert(array_map(
                            fn ($id) => ['record_type' => $type, 'record_id' => $id, 'created_at' => $now],
                            $chunk
                        ));
                    }
                }

                // Stock gained or lost before the starting counts were taken
                // belongs in them; anything later shows as Over or Under.
                self::shiftStartingCounts(self::gainedBeforeStart(self::records()), +1);
            });

            SystemSettings::put(SystemSettings::DATA, [
                'sampleLoadedAt' => Carbon::now()->toIso8601String(),
                'sampleLoadedBy' => trim("{$by->first_name} {$by->last_name}"),
            ], $by->id);
        });
    }

    /**
     * Remove every sample record.
     *
     * @return array{itemsToCheck: string[]} items lent out for real from units only the samples had added
     */
    public static function remove(User $by): array
    {
        return self::exclusively(function () use ($by) {
            if (!self::isOn()) {
                throw new \DomainException('Sample data is already off.');
            }

            $toCheck = DB::transaction(function () {
                $records = self::records();
                $movements = self::movements($records);
                $gained = self::gainedBeforeStart($records);

                $undo = new StockUndo();
                $undo->addMovements($movements);
                $toCheck = self::restoreStock($undo);
                self::shiftStartingCounts($gained, -1);

                self::deleteRecords($records, $movements);
                return $toCheck;
            });

            SystemSettings::put(SystemSettings::DATA, ['sampleLoadedAt' => null, 'sampleLoadedBy' => null], $by->id);

            return ['itemsToCheck' => $toCheck];
        });
    }

    /**
     * Runs one data change at a time.
     *
     * @template T
     * @param  \Closure(): T  $work
     * @return T
     */
    public static function exclusively(\Closure $work): mixed
    {
        @set_time_limit(self::LOCK_SECONDS);
        $lock = Cache::lock(self::LOCK, self::LOCK_SECONDS);
        if (!$lock->get()) {
            throw new \DomainException('Another data change is still running. Try again in a minute.');
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    // ── What belongs to the samples ─────────────────────────────────────────

    /**
     * Ids of the sample records by table. Replacement cases that staff opened
     * on a sample request or walk-in while practising are samples too.
     *
     * @return array<string, int[]>
     */
    public static function records(): array
    {
        $records = DB::table('sample_records')->get(['record_type', 'record_id'])
            ->groupBy('record_type')
            ->map(fn ($rows) => $rows->pluck('record_id')->map(fn ($id) => (int) $id)->all())
            ->all();

        $cases = collect($records['replacement_obligations'] ?? [])
            ->concat(StockUndo::whereInChunks('replacement_obligations', 'borrow_request_id', $records['borrow_requests'] ?? [])->pluck('id'))
            ->concat(StockUndo::whereInChunks('replacement_obligations', 'walk_in_transaction_id', $records['walk_in_transactions'] ?? [])->pluck('id'));
        $records['replacement_obligations'] = $cases->map(fn ($id) => (int) $id)->unique()->values()->all();

        // Lines staff added under a sample deed.
        $donations = collect($records['donations'] ?? [])
            ->concat(StockUndo::whereInChunks('donations', 'deed_id', $records['donation_deeds'] ?? [])->pluck('id'));
        $records['donations'] = $donations->map(fn ($id) => (int) $id)->unique()->values()->all();

        return $records;
    }

    /** Every stock ledger row the sample records caused. */
    public static function movements(array $records): Collection
    {
        $rows = StockUndo::whereInChunks('stock_movements', 'id', $records['stock_movements'] ?? []);
        foreach ([
            'borrow_request' => 'borrow_requests',
            'walk_in' => 'walk_in_transactions',
            'replacement' => 'replacement_obligations',
            'donation' => 'donations',
        ] as $source => $table) {
            foreach (array_chunk($records[$table] ?? [], 500) as $chunk) {
                $rows = $rows->concat(DB::table('stock_movements')
                    ->where('source_type', $source)
                    ->whereIn('source_id', array_map('strval', $chunk))
                    ->get());
            }
        }
        return $rows->unique('id')->values();
    }

    /**
     * Units the samples added to (or took from) what the school owns before
     * the current starting counts were taken, by item. Loans are not counted:
     * a lent or owed unit is still owned.
     *
     * @return array<int, int>
     */
    private static function gainedBeforeStart(array $records): array
    {
        $start = StockUndo::startingCountsTakenAt();
        $before = fn ($at) => $at && Carbon::parse($at)->lt($start);
        $gained = [];
        $add = function ($itemId, int $units) use (&$gained) {
            if ($itemId && $units !== 0) {
                $gained[(int) $itemId] = ($gained[(int) $itemId] ?? 0) + $units;
            }
        };

        foreach (StockUndo::whereInChunks('donations', 'id', $records['donations'] ?? []) as $d) {
            if ($before($d->created_at)) $add($d->inventory_item_id, (int) $d->quantity);
        }
        foreach (StockUndo::whereInChunks('stock_movements', 'id', $records['stock_movements'] ?? []) as $m) {
            if ($before($m->created_at)) $add($m->item_id, (int) $m->change);
        }
        // The same definition of a surplus as InventoryVariance::overEntries().
        foreach (StockUndo::whereInChunks('replacement_obligations', 'id', $records['replacement_obligations'] ?? []) as $o) {
            if ($before($o->updated_at)) $add($o->item_id, max(0, (int) $o->amount_paid + (int) $o->surplus_quantity - (int) $o->quantity));
        }
        foreach (StockUndo::whereInChunks('borrow_request_items', 'borrow_request_id', $records['borrow_requests'] ?? []) as $l) {
            if ($before($l->inspection_date)) $add($l->item_id, (int) $l->over_returned_quantity);
        }

        return $gained;
    }

    // ── Taking it back ──────────────────────────────────────────────────────

    private static function shiftStartingCounts(array $units, int $direction): void
    {
        foreach (DB::table('inventory_items')->whereIn('id', array_keys($units))->lockForUpdate()->get(['id', 'eom_count']) as $item) {
            DB::table('inventory_items')->where('id', $item->id)->update([
                'eom_count' => max(0, (int) $item->eom_count + $direction * $units[$item->id]),
            ]);
        }
    }

    /** @return string[] names of items whose count could not be fully put back */
    private static function restoreStock(StockUndo $undo): array
    {
        $toCheck = [];
        $now = Carbon::now()->toDateTimeString();
        foreach (DB::table('inventory_items')->whereIn('id', $undo->itemIds())->orderBy('id')->lockForUpdate()->get() as $item) {
            $to = $undo->restored($item);
            DB::table('inventory_items')->where('id', $item->id)->update([
                'quantity' => $to['quantity'],
                'donations' => $to['donations'],
                // Shown to the custodian as a count to check, like a pickup
                // beyond the recorded count.
                'stock_discrepancy' => max(0, (int) $item->stock_discrepancy - $to['shortfall']) + $to['missing'],
                'updated_at' => $now,
            ]);
            if ($to['missing'] > 0) {
                $toCheck[] = $item->name;
            }
        }
        return $toCheck;
    }

    private static function deleteRecords(array $records, Collection $movements): void
    {
        $requests = $records['borrow_requests'] ?? [];
        $movementIds = $movements->pluck('id')->map(fn ($id) => (int) $id)->all();

        // Activity log rows written while people worked on the samples: they
        // name the ledger row or the request they belong to.
        $logs = $records['inventory_history'] ?? [];
        $isSampleMove = array_flip($movementIds);
        $isSampleRequest = array_flip($requests);
        $since = DB::table('sample_records')->min('created_at');
        foreach (DB::table('inventory_history')->where('timestamp', '>=', $since)->whereNotNull('metadata')->get(['id', 'metadata']) as $log) {
            $meta = json_decode($log->metadata, true) ?: [];
            if (isset($isSampleMove[(int) ($meta['stockMovementId'] ?? 0)]) || isset($isSampleRequest[(int) ($meta['borrowRequestId'] ?? 0)])) {
                $logs[] = (int) $log->id;
            }
        }

        StockUndo::deleteInChunks('inventory_history', 'id', array_unique($logs));
        StockUndo::deleteInChunks('stock_movements', 'id', $movementIds);
        StockUndo::deleteInChunks('notifications', 'borrow_request_id', $requests);
        // Lines, events and case history go with their parent (cascade).
        StockUndo::deleteInChunks('replacement_obligations', 'id', $records['replacement_obligations'] ?? []);
        StockUndo::deleteInChunks('borrow_requests', 'id', $requests);
        StockUndo::deleteInChunks('walk_in_transactions', 'id', $records['walk_in_transactions'] ?? []);
        StockUndo::deleteInChunks('donations', 'id', $records['donations'] ?? []);
        StockUndo::deleteInChunks('donation_deeds', 'id', $records['donation_deeds'] ?? []);

        DB::table('sample_records')->delete();
    }
}

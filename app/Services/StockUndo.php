<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out, and takes back, what a set of records did to the stock counts.
 *
 * An effect is kept per item as the change to each stock bucket (`quantity`,
 * `donations`) plus the units handed over beyond the recorded count
 * (`shortfall`). Undoing subtracts the effect. Nothing here writes to the
 * stock ledger: it is used when the records behind the stock moves are
 * themselves being removed (SampleData, DataReset).
 */
class StockUndo
{
    /** @var array<int, array{q:int, d:int, shortfall:int}> */
    private array $effects = [];

    public function add(?int $itemId, int $quantity, int $donations = 0, int $shortfall = 0): void
    {
        if (!$itemId) {
            return;
        }
        $e = $this->effects[$itemId] ?? ['q' => 0, 'd' => 0, 'shortfall' => 0];
        $this->effects[$itemId] = [
            'q' => $e['q'] + $quantity,
            'd' => $e['d'] + $donations,
            'shortfall' => $e['shortfall'] + $shortfall,
        ];
    }

    /** Adds the effect of stock ledger rows. */
    public function addMovements(iterable $movements): void
    {
        foreach ($movements as $m) {
            $this->add(
                $m->item_id ? (int) $m->item_id : null,
                (int) $m->quantity_after - (int) $m->quantity_before,
                (int) $m->donations_after - (int) $m->donations_before,
                (int) $m->shortfall,
            );
        }
    }

    /** @return int[] */
    public function itemIds(): array
    {
        return array_keys($this->effects);
    }

    /**
     * An item's counts with the effect taken back. A bucket that would go
     * below zero is topped up from the other one, because later real loans may
     * have drawn from either. `missing` is what neither bucket could cover:
     * real loans took units that only the removed records had added.
     *
     * @return array{quantity:int, donations:int, missing:int, shortfall:int}
     */
    public function restored(object $item): array
    {
        $e = $this->effects[(int) $item->id] ?? ['q' => 0, 'd' => 0, 'shortfall' => 0];
        $q = (int) $item->quantity - $e['q'];
        $d = (int) $item->donations - $e['d'];

        if ($q < 0) {
            $d += $q;
            $q = 0;
        }
        if ($d < 0) {
            $q += $d;
            $d = 0;
        }

        return [
            'quantity' => max(0, $q),
            'donations' => $d,
            'missing' => max(0, -$q),
            'shortfall' => $e['shortfall'],
        ];
    }

    /**
     * When the current starting counts (`eom_count`) were taken: the latest
     * month-end close, or the start of this month before the first one.
     * Changes from before it are already inside the starting count.
     */
    public static function startingCountsTakenAt(): Carbon
    {
        $monthStart = Carbon::now()->startOfMonth();
        $closedAt = DB::table('inventory_period_closings')->max('closed_at');

        return $closedAt && Carbon::parse($closedAt)->gt($monthStart) ? Carbon::parse($closedAt) : $monthStart;
    }

    /** Splits a long id list, so no query carries more parameters than a driver allows. */
    public static function whereInChunks(string $table, string $column, array $ids, int $size = 500): Collection
    {
        $rows = collect();
        foreach (array_chunk(array_values($ids), $size) as $chunk) {
            $rows = $rows->concat(DB::table($table)->whereIn($column, $chunk)->get());
        }
        return $rows;
    }

    public static function deleteInChunks(string $table, string $column, array $ids, int $size = 500): int
    {
        $deleted = 0;
        foreach (array_chunk(array_values($ids), $size) as $chunk) {
            $deleted += DB::table($table)->whereIn($column, $chunk)->delete();
        }
        return $deleted;
    }
}

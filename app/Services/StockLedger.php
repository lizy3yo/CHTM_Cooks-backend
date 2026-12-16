<?php

namespace App\Services;

use App\Models\InventoryActivityLog;
use App\Models\InventoryItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The only way stock counts change. Every move locks the item row, applies
 * the change, and writes one row to the stock ledger (stock_movements) with
 * the count before and after, the reason, the person and the cause.
 *
 * An item's stock lives in two buckets: `quantity` (the school's own units)
 * and `donations` (donated units). Units going out are taken from quantity
 * first, then donations; units coming back go to quantity. Stock is a
 * physical count and never goes below zero: units handed over beyond the
 * recorded count are returned as a shortfall for the caller to record.
 */
class StockLedger
{
    /** Movement types, with the words shown to people. */
    public const TYPES = [
        'item_created' => 'Item added',
        'adjustment' => 'Manual adjustment',
        'edit' => 'Count edited',
        'pickup' => 'Picked up (request)',
        'return' => 'Returned (request)',
        'walk_in_out' => 'Walk-in borrowed',
        'walk_in_return' => 'Walk-in returned',
        'confidential_out' => 'Confidential release',
        'confidential_return' => 'Confidential return',
        'donation' => 'Donation received',
        'donation_edit' => 'Donation corrected',
        'donation_removed' => 'Donation removed',
        'replacement_received' => 'Replacement received',
        'count_correction' => 'Physical count correction',
        'reconcile' => 'Count fixed',
        'import' => 'Imported',
        'condition' => 'Condition changed',
        'repair_out' => 'Sent for repair',
        'repair_return' => 'Back from repair',
        'disposal' => 'Written off',
    ];

    /**
     * Types that are a custodian's deliberate change to the count. They are
     * also written to the inventory activity log in the shape the monthly
     * variance report reads (InventoryVariance::adjustments).
     */
    private const VARIANCE_LOGGED = ['adjustment', 'walk_in_out', 'walk_in_return', 'confidential_out', 'confidential_return', 'count_correction', 'repair_out', 'repair_return', 'disposal'];

    /**
     * Change the condition of units: send shelf units for repair, bring them
     * back, or write units off (from the shelf or from repair).
     *
     * Units under repair are still owned but cannot be lent. Written-off units
     * leave the school's stock for good and are kept as a running total.
     *
     * @param  string  $action  to_repair | from_repair | dispose_shelf | dispose_repair
     * @throws \DomainException when there are not enough units to move
     */
    public static function condition(int $itemId, string $action, int $units, string $reason, array $options = []): array
    {
        if ($units < 1) {
            throw new \DomainException('Enter at least one unit.');
        }

        return DB::transaction(function () use ($itemId, $action, $units, $reason, $options) {
            $item = InventoryItem::lockForUpdate()->findOrFail($itemId);
            $shelf = max(0, (int) $item->quantity) + max(0, (int) $item->donations);
            $repair = (int) $item->under_repair;
            $options['repairBefore'] = $repair;

            switch ($action) {
                case 'to_repair':
                    if ($units > $shelf) {
                        throw new \DomainException("Only {$shelf} on the shelf.");
                    }
                    $item->under_repair = $repair + $units;
                    return self::apply($item, -$units, 'repair_out', $options + ['reason' => 'Repair: ' . $reason]);

                case 'from_repair':
                    if ($units > $repair) {
                        throw new \DomainException("Only {$repair} under repair.");
                    }
                    $item->under_repair = $repair - $units;
                    return self::apply($item, $units, 'repair_return', $options + ['reason' => 'Repair: ' . $reason, 'bucket' => 'quantity']);

                case 'dispose_shelf':
                    if ($units > $shelf) {
                        throw new \DomainException("Only {$shelf} on the shelf.");
                    }
                    $item->disposed = (int) $item->disposed + $units;
                    return self::apply($item, -$units, 'disposal', $options + ['reason' => $reason]);

                case 'dispose_repair':
                    if ($units > $repair) {
                        throw new \DomainException("Only {$repair} under repair.");
                    }
                    // Nothing leaves the shelf: the units were already off it.
                    $item->under_repair = $repair - $units;
                    $item->disposed = (int) $item->disposed + $units;
                    $item->save();
                    $before = ['q' => (int) $item->quantity, 'd' => (int) $item->donations];
                    $movement = self::record($item, 0, 'disposal', $before, 0, $options + ['reason' => $reason, 'writtenOff' => $units]);
                    return ['item' => $item, 'applied' => 0, 'shortfall' => 0, 'movement' => $movement];
            }

            throw new \DomainException('Unknown condition change.');
        });
    }

    /**
     * Stock level of an item: 'out' when nothing is on the shelf, 'low' when
     * the good units the school owns (on the shelf plus on loan) are at or
     * below the reorder level, otherwise 'in'.
     */
    public static function level(int $shelf, int $owned, ?int $reorderLevel): string
    {
        if ($shelf <= 0) {
            return 'out';
        }
        if ($reorderLevel !== null && $owned <= $reorderLevel) {
            return 'low';
        }
        return 'in';
    }

    /** Good units owned: on the shelf plus out with borrowers (requests and walk-ins). */
    public static function ownedGood(InventoryItem $item): int
    {
        $out = AvailabilityService::currentlyOut([(int) $item->id])[(int) $item->id] ?? 0;
        return max(0, (int) $item->quantity) + max(0, (int) $item->donations) + $out;
    }

    /**
     * Tells the custodians once when an item drops to its reorder level, and
     * re-arms when it goes back above it.
     */
    private static function checkLowStock(InventoryItem $item): void
    {
        if ($item->reorder_level === null) {
            return;
        }
        $owned = self::ownedGood($item);
        $low = $owned <= (int) $item->reorder_level;

        if (!$low) {
            if ($item->low_stock_alerted_at) {
                $item->low_stock_alerted_at = null;
                $item->saveQuietly();
            }
            return;
        }
        if ($item->low_stock_alerted_at) {
            return;
        }

        $item->low_stock_alerted_at = Carbon::now();
        $item->saveQuietly();

        $unit = $item->unit ?: 'units';
        foreach (\App\Models\User::whereIn('role', ['custodian', 'superadmin'])->where('is_active', true)->get() as $user) {
            \App\Models\Notification::create([
                'user_id' => $user->id,
                'audience_role' => $user->role,
                'type' => 'inventory_low_stock',
                'title' => 'Running low: ' . $item->name,
                'message' => "Only {$owned} {$unit} left (reorder level {$item->reorder_level}). Consider buying more.",
                'link' => '/' . $user->role . '/inventory?item=' . $item->id,
                'metadata' => ['itemId' => (string) $item->id, 'owned' => $owned, 'reorderLevel' => (int) $item->reorder_level],
                'is_read' => false,
            ]);
        }
    }

    /**
     * Move stock. Positive $change adds, negative removes.
     *
     * Options: bucket ('auto' | 'quantity' | 'donations'), reason, sourceType,
     * sourceId, sourceLabel, user (a User, defaults to the signed-in one).
     *
     * @return array{item: InventoryItem, applied: int, shortfall: int, movement: object|null}
     */
    public static function move(int $itemId, int $change, string $type, array $options = []): array
    {
        return DB::transaction(function () use ($itemId, $change, $type, $options) {
            /** @var InventoryItem $item */
            $item = InventoryItem::withTrashed()->lockForUpdate()->findOrFail($itemId);
            return self::apply($item, $change, $type, $options);
        });
    }

    /**
     * Set the count to an exact number (a physical count or a direct edit),
     * recording the difference as a movement.
     */
    public static function setCount(int $itemId, ?int $quantity, ?int $donations, string $type, array $options = []): array
    {
        return DB::transaction(function () use ($itemId, $quantity, $donations, $type, $options) {
            $item = InventoryItem::withTrashed()->lockForUpdate()->findOrFail($itemId);
            $before = ['q' => (int) $item->quantity, 'd' => (int) $item->donations];
            $newQ = $quantity ?? $before['q'];
            $newD = $donations ?? $before['d'];
            $change = ($newQ + $newD) - ($before['q'] + $before['d']);
            if ($newQ === $before['q'] && $newD === $before['d']) {
                return ['item' => $item, 'applied' => 0, 'shortfall' => 0, 'movement' => null];
            }
            $item->quantity = max(0, $newQ);
            $item->donations = max(0, $newD);
            $item->save();
            $movement = self::record($item, $change, $type, $before, 0, $options);
            return ['item' => $item, 'applied' => $change, 'shortfall' => 0, 'movement' => $movement];
        });
    }

    /** Records the starting count of a new item (created or imported). */
    public static function opening(InventoryItem $item, string $type = 'item_created', array $options = []): void
    {
        $total = (int) $item->quantity + (int) $item->donations;
        if ($total === 0) {
            return;
        }
        self::record($item, $total, $type, ['q' => 0, 'd' => 0], 0, $options);
    }

    /** Applies a move to an item already locked by the caller's transaction. */
    public static function apply(InventoryItem $item, int $change, string $type, array $options = []): array
    {
        $before = ['q' => (int) $item->quantity, 'd' => (int) $item->donations];
        $bucket = $options['bucket'] ?? 'auto';
        $shortfall = 0;

        if ($change >= 0) {
            if ($bucket === 'donations') {
                $item->donations = $before['d'] + $change;
            } else {
                $item->quantity = $before['q'] + $change;
            }
        } else {
            $need = -$change;
            if ($bucket === 'donations') {
                $fromD = min($need, max(0, $before['d']));
                $fromQ = 0;
            } elseif ($bucket === 'quantity') {
                $fromQ = min($need, max(0, $before['q']));
                $fromD = 0;
            } else {
                $fromQ = min($need, max(0, $before['q']));
                $fromD = min($need - $fromQ, max(0, $before['d']));
            }
            $shortfall = $need - $fromQ - $fromD;
            $item->quantity = max(0, $before['q']) - $fromQ;
            $item->donations = max(0, $before['d']) - $fromD;
        }

        if ($change === 0) {
            return ['item' => $item, 'applied' => 0, 'shortfall' => 0, 'movement' => null];
        }

        $item->save();
        $applied = ($item->quantity + $item->donations) - ($before['q'] + $before['d']);
        $movement = self::record($item, $applied, $type, $before, $shortfall, $options);

        return ['item' => $item, 'applied' => $applied, 'shortfall' => $shortfall, 'movement' => $movement];
    }

    private static function record(InventoryItem $item, int $applied, string $type, array $before, int $shortfall, array $options): object
    {
        $user = $options['user'] ?? auth()->user();
        $userName = $user ? trim($user->first_name . ' ' . $user->last_name) : 'System';
        $now = Carbon::now();
        $reason = isset($options['reason']) ? trim((string) $options['reason']) : null;

        $row = [
            'item_id' => $item->id,
            'item_name' => $item->name,
            'type' => $type,
            'change' => $applied,
            'quantity_before' => $before['q'],
            'quantity_after' => (int) $item->quantity,
            'donations_before' => $before['d'],
            'donations_after' => (int) $item->donations,
            'shortfall' => $shortfall,
            'repair_before' => $options['repairBefore'] ?? null,
            'repair_after' => isset($options['repairBefore']) ? (int) $item->under_repair : null,
            'reason' => $reason ?: null,
            'source_type' => $options['sourceType'] ?? null,
            'source_id' => isset($options['sourceId']) ? (string) $options['sourceId'] : null,
            'source_label' => $options['sourceLabel'] ?? null,
            'user_id' => $user->id ?? null,
            'user_name' => $userName,
            'created_at' => $now,
        ];
        $row['id'] = DB::table('stock_movements')->insertGetId($row);

        // Keeps the monthly variance report's view of deliberate changes.
        if (in_array($type, self::VARIANCE_LOGGED, true) && $user) {
            $changes = [];
            if ($before['q'] !== (int) $item->quantity) {
                $changes[] = ['field' => 'quantity', 'oldValue' => $before['q'], 'newValue' => (int) $item->quantity];
            }
            if ($before['d'] !== (int) $item->donations) {
                $changes[] = ['field' => 'donations', 'oldValue' => $before['d'], 'newValue' => (int) $item->donations];
            }
            InventoryActivityLog::create([
                'action' => 'item_updated',
                'entity_type' => 'item',
                'entity_id' => $item->id,
                'entity_name' => $item->name,
                'user_id' => $user->id,
                'user_name' => $userName,
                'user_role' => $user->role,
                'changes' => $changes,
                'metadata' => ['adjustment' => [
                    'type' => ($applied >= 0 && empty($options['writtenOff'])) ? 'add' : 'subtract',
                    'reason' => $reason ?: self::TYPES[$type],
                ], 'stockMovementId' => $row['id']] + (!empty($options['writtenOff']) ? ['writtenOff' => (int) $options['writtenOff']] : []),
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
                'timestamp' => $now,
            ]);
        }

        try {
            self::checkLowStock($item);
        } catch (\Throwable $e) {
            // An alert must never undo a stock change.
            \Log::warning('Low stock check failed: ' . $e->getMessage());
        }

        return (object) $row;
    }

    /** API shape of a ledger row. */
    public static function transform(object $m): array
    {
        return [
            'id' => (string) $m->id,
            'itemId' => $m->item_id ? (string) $m->item_id : null,
            'itemName' => $m->item_name,
            'type' => $m->type,
            'typeLabel' => self::TYPES[$m->type] ?? ucfirst(str_replace('_', ' ', $m->type)),
            'change' => (int) $m->change,
            'before' => (int) $m->quantity_before + (int) $m->donations_before,
            'after' => (int) $m->quantity_after + (int) $m->donations_after,
            'quantityBefore' => (int) $m->quantity_before,
            'quantityAfter' => (int) $m->quantity_after,
            'donationsBefore' => (int) $m->donations_before,
            'donationsAfter' => (int) $m->donations_after,
            'shortfall' => (int) $m->shortfall,
            'repairBefore' => isset($m->repair_before) ? (int) $m->repair_before : null,
            'repairAfter' => isset($m->repair_after) ? (int) $m->repair_after : null,
            'reason' => $m->reason,
            'sourceType' => $m->source_type,
            'sourceId' => $m->source_id,
            'sourceLabel' => $m->source_label,
            'userName' => $m->user_name,
            'createdAt' => Carbon::parse($m->created_at)->toIso8601String(),
        ];
    }
}

<?php

namespace App\Services;

use App\Http\Controllers\WalkInTransactionController;
use App\Models\User;
use App\Models\WalkInTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Instructors see only their own classes' people. Lab-wide records they may
 * read (stock history, the variance report) keep the numbers but drop the
 * names of borrowers from other classes.
 */
class InstructorPrivacy
{
    public const OTHER = 'Another class';

    public static function applies(?User $user): bool
    {
        return $user !== null && $user->role === 'instructor';
    }

    /** @return array<string,true> request ids the instructor follows */
    public static function requestIds(User $user): array
    {
        return array_fill_keys(ReplacementCases::instructorRequestIds($user)->pluck('id')->map(fn ($id) => (string) $id)->all(), true);
    }

    /** @return array<string,true> walk-in ids the instructor may see */
    public static function walkInIds(User $user): array
    {
        return array_fill_keys(WalkInTransactionController::scopeForViewer(WalkInTransaction::query(), $user)
            ->pluck('id')->map(fn ($id) => (string) $id)->all(), true);
    }

    /** Stock movement rows (StockLedger::transform shape). */
    public static function movements(iterable $rows, User $user): array
    {
        $walkIns = null;
        $out = [];
        foreach ($rows as $row) {
            if (($row['sourceType'] ?? null) === 'walk_in') {
                $walkIns ??= self::walkInIds($user);
                if (!isset($walkIns[(string) $row['sourceId']])) {
                    $row['reason'] = str_starts_with((string) $row['reason'], 'Walk-in return') ? 'Walk-in return (another class)' : 'Walk-in borrowing (another class)';
                }
            }
            $out[] = $row;
        }
        return $out;
    }

    /** Activity log rows: walk-in reasons point at their stock movement. */
    public static function activityLogs(iterable $rows, User $user): array
    {
        $rows = collect($rows)->all();
        $movementIds = collect($rows)->map(fn ($r) => $r['metadata']['stockMovementId'] ?? null)->filter()->unique()->values()->all();
        if (!$movementIds) return $rows;

        $sources = DB::table('stock_movements')->whereIn('id', $movementIds)->where('source_type', 'walk_in')
            ->pluck('source_id', 'id')->all();
        if (!$sources) return $rows;

        $walkIns = self::walkInIds($user);
        foreach ($rows as &$row) {
            $mid = $row['metadata']['stockMovementId'] ?? null;
            if ($mid !== null && isset($sources[$mid]) && !isset($walkIns[(string) $sources[$mid]])) {
                $reason = (string) ($row['metadata']['adjustment']['reason'] ?? '');
                $row['metadata']['adjustment']['reason'] = str_starts_with($reason, 'Walk-in return') ? 'Walk-in return (another class)' : 'Walk-in borrowing (another class)';
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Any report shape: entries carrying `person` with a request number or
     * walk-in reference from another class lose the name.
     */
    public static function report(array $data, User $user): array
    {
        $requests = self::requestIds($user);
        $codes = [];
        foreach (array_keys($requests) as $id) {
            $codes['REQ-' . strtoupper(substr($id, -6))] = true;
        }
        $refs = array_fill_keys(WalkInTransaction::whereIn('id', array_keys(self::walkInIds($user)))->pluck('reference')->all(), true);

        $walk = function (array $node) use (&$walk, $requests, $codes, $refs): array {
            if (array_key_exists('person', $node)) {
                $ref = (string) ($node['reference'] ?? '');
                $reqId = isset($node['requestId']) ? (string) $node['requestId'] : '';
                $fromRequest = $reqId !== '' || str_starts_with($ref, 'REQ-');
                $fromWalkIn = !$fromRequest && str_starts_with($ref, 'W-');
                $hidden = ($fromRequest && !isset($requests[$reqId]) && !isset($codes[$ref]))
                    || ($fromWalkIn && !isset($refs[$ref]));
                if ($hidden) {
                    $node['person'] = self::OTHER;
                    $node['reference'] = null;
                    if (array_key_exists('requestId', $node)) $node['requestId'] = null;
                }
            }
            foreach ($node as $k => $v) {
                if (is_array($v)) $node[$k] = $walk($v);
            }
            return $node;
        };

        return $walk($data);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\InventoryItem;
use App\Services\StockLedger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Physical counts (count sheets).
 *
 * A custodian counts the shelves and submits what is actually there. Nothing
 * changes until the count is approved; approval then writes each difference
 * to the stock ledger as a "physical count correction", which the monthly
 * close picks up.
 *
 * Roles: custodian and superadmin submit; custodian, superadmin and admin
 * approve or reject; every staff role can read.
 */
class StockCountController extends Controller
{
    /** GET /api/inventory/counts */
    public function index(Request $request)
    {
        $counts = DB::table('stock_counts')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(min(200, max(1, (int) $request->query('limit', 50))))
            ->get();

        $stats = DB::table('stock_count_lines')
            ->whereIn('stock_count_id', $counts->pluck('id'))
            ->selectRaw('stock_count_id, COUNT(*) as items, SUM(CASE WHEN counted <> expected THEN 1 ELSE 0 END) as differences, SUM(counted - expected) as net')
            ->groupBy('stock_count_id')
            ->get()
            ->keyBy('stock_count_id');

        return response()->json([
            'counts' => $counts->map(fn ($c) => $this->transform($c, $stats[$c->id] ?? null))->values(),
        ]);
    }

    /** GET /api/inventory/counts/{id} */
    public function show($id)
    {
        $count = DB::table('stock_counts')->find($id);
        if (!$count) {
            return response()->json(['error' => 'Count not found'], 404);
        }
        $lines = DB::table('stock_count_lines')->where('stock_count_id', $count->id)->orderBy('item_name')->get();

        return response()->json($this->transform($count, null) + [
            'lines' => $lines->map(fn ($l) => [
                'id' => (string) $l->id,
                'itemId' => $l->item_id ? (string) $l->item_id : null,
                'itemName' => $l->item_name,
                'location' => $l->location,
                'expected' => (int) $l->expected,
                'counted' => (int) $l->counted,
                'difference' => (int) $l->counted - (int) $l->expected,
                'reason' => $l->reason,
                'applied' => $l->applied !== null ? (int) $l->applied : null,
            ])->values(),
        ]);
    }

    /**
     * POST /api/inventory/counts — submit a count.
     * Body: lines [{itemId, counted, reason?}], scopeLabel?, notes?
     * "Expected" is read from the system at the moment of submitting.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'lines' => 'required|array|min:1|max:2000',
            'lines.*.itemId' => 'required|integer',
            'lines.*.counted' => 'required|integer|min:0|max:1000000',
            'lines.*.reason' => 'nullable|string|max:255',
            'scopeLabel' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:2000',
        ], [
            'lines.required' => 'Count at least one item.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first(), 'details' => $validator->errors()], 400);
        }

        $lines = collect($request->input('lines'))->keyBy(fn ($l) => (int) $l['itemId']);
        $items = InventoryItem::whereIn('id', $lines->keys())->get()->keyBy('id');
        if ($items->count() !== $lines->count()) {
            return response()->json(['error' => 'Some items on the sheet no longer exist. Reload the sheet and count again.'], 422);
        }

        // Every difference needs a reason, so the approver knows what happened.
        foreach ($lines as $itemId => $line) {
            $item = $items[$itemId];
            $expected = max(0, (int) $item->quantity) + max(0, (int) $item->donations);
            if ((int) $line['counted'] !== $expected && trim((string) ($line['reason'] ?? '')) === '') {
                return response()->json(['error' => "Say why the count for {$item->name} is different ({$line['counted']} counted, {$expected} expected)."], 422);
            }
        }

        $user = auth()->user();
        $now = Carbon::now();

        $id = DB::transaction(function () use ($lines, $items, $user, $now, $request) {
            $id = DB::table('stock_counts')->insertGetId([
                'reference' => 'TMP-' . bin2hex(random_bytes(6)),
                'status' => 'submitted',
                'scope_label' => $request->input('scopeLabel'),
                'notes' => $request->input('notes'),
                'counted_by' => $user->id,
                'counted_by_name' => trim($user->first_name . ' ' . $user->last_name),
                'submitted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('stock_counts')->where('id', $id)->update(['reference' => 'CNT-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);

            $rows = [];
            foreach ($lines as $itemId => $line) {
                $item = $items[$itemId];
                $rows[] = [
                    'stock_count_id' => $id,
                    'item_id' => $item->id,
                    'item_name' => mb_substr($item->name . ($item->specification ? ' · ' . $item->specification : ''), 0, 255),
                    'location' => $item->location,
                    'expected' => max(0, (int) $item->quantity) + max(0, (int) $item->donations),
                    'counted' => (int) $line['counted'],
                    'reason' => trim((string) ($line['reason'] ?? '')) ?: null,
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('stock_count_lines')->insert($chunk);
            }
            return $id;
        });

        return $this->show($id)->setStatusCode(201);
    }

    /**
     * POST /api/inventory/counts/{id}/approve — apply the differences.
     *
     * Each difference is applied as a change (counted − expected), not as an
     * absolute number, so a loan or return between the count and the
     * approval is not undone.
     */
    public function approve(Request $request, $id)
    {
        $user = auth()->user();
        $note = trim((string) $request->input('note', '')) ?: null;

        try {
            DB::transaction(function () use ($id, $user, $note) {
                $count = DB::table('stock_counts')->where('id', $id)->lockForUpdate()->first();
                if (!$count) {
                    throw new \InvalidArgumentException('Count not found');
                }
                if ($count->status !== 'submitted') {
                    throw new \DomainException('This count has already been ' . $count->status . '.');
                }

                foreach (DB::table('stock_count_lines')->where('stock_count_id', $count->id)->get() as $line) {
                    $difference = (int) $line->counted - (int) $line->expected;
                    $applied = 0;
                    if ($difference !== 0 && $line->item_id && InventoryItem::whereKey($line->item_id)->exists()) {
                        $result = StockLedger::move((int) $line->item_id, $difference, 'count_correction', [
                            'reason' => "Physical count {$count->reference}: " . ($line->reason ?: 'count difference'),
                            'sourceType' => 'stock_count',
                            'sourceId' => $count->id,
                            'sourceLabel' => $count->reference,
                            'user' => $user,
                        ]);
                        $applied = (int) $result['applied'];
                    }
                    DB::table('stock_count_lines')->where('id', $line->id)->update(['applied' => $applied]);
                }

                DB::table('stock_counts')->where('id', $count->id)->update([
                    'status' => 'approved',
                    'reviewed_by' => $user->id,
                    'reviewed_by_name' => trim($user->first_name . ' ' . $user->last_name),
                    'reviewed_at' => Carbon::now(),
                    'review_note' => $note,
                    'updated_at' => Carbon::now(),
                ]);
            });
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        }

        return $this->show($id);
    }

    /** POST /api/inventory/counts/{id}/reject — close without changing stock. */
    public function reject(Request $request, $id)
    {
        $note = trim((string) $request->input('note', ''));
        if ($note === '') {
            return response()->json(['error' => 'Say why the count is rejected, so it can be redone properly.'], 400);
        }
        $user = auth()->user();

        $updated = DB::table('stock_counts')->where('id', $id)->where('status', 'submitted')->update([
            'status' => 'rejected',
            'reviewed_by' => $user->id,
            'reviewed_by_name' => trim($user->first_name . ' ' . $user->last_name),
            'reviewed_at' => Carbon::now(),
            'review_note' => $note,
            'updated_at' => Carbon::now(),
        ]);
        if (!$updated) {
            return DB::table('stock_counts')->where('id', $id)->exists()
                ? response()->json(['error' => 'This count has already been reviewed.'], 409)
                : response()->json(['error' => 'Count not found'], 404);
        }

        return $this->show($id);
    }

    private function transform(object $c, ?object $stats): array
    {
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;
        return [
            'id' => (string) $c->id,
            'reference' => $c->reference,
            'status' => $c->status,
            'scopeLabel' => $c->scope_label,
            'notes' => $c->notes,
            'countedBy' => $c->counted_by_name,
            'submittedAt' => $iso($c->submitted_at),
            'reviewedBy' => $c->reviewed_by_name,
            'reviewedAt' => $iso($c->reviewed_at),
            'reviewNote' => $c->review_note,
        ] + ($stats ? [
            'itemCount' => (int) $stats->items,
            'differenceCount' => (int) $stats->differences,
            'netDifference' => (int) $stats->net,
        ] : []);
    }
}

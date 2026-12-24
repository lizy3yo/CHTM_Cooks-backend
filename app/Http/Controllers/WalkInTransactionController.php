<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\WalkInTransaction;
use App\Models\WalkInTransactionItem;
use App\Models\InventoryItem;
use App\Services\AvailabilityService;
use App\Services\ReplacementCases;
use App\Services\StockLedger;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use DB;

class WalkInTransactionController extends Controller
{
    /** Roles allowed to view walk-in transactions. */
    private const VIEW_ROLES = ['instructor', 'custodian', 'superadmin', 'admin'];

    /** Roles allowed to record / return walk-in transactions (instructors only for their classes). */
    private const MANAGE_ROLES = ['instructor', 'custodian', 'superadmin', 'admin'];

    /**
     * @param WalkInTransaction|\stdClass $t
     */
    private function transform($t): array
    {
        return [
            // The reference is what the UI shows and keys on as the transaction id.
            'id' => $t->reference,
            'dbId' => (string) $t->id,
            'studentName' => $t->student_name,
            'studentId' => $t->student_identifier ?? '',
            // The registered borrower's account and photo (guests have neither).
            'studentUserId' => !empty($t->student_id) ? (string) $t->student_id : null,
            'studentPhotoUrl' => !empty($t->student_id) && $t instanceof WalkInTransaction ? $t->student?->profile_photo_url : null,
            'email' => $t->email ?? '',
            'classCode' => $t->class_code ?? '',
            'purpose' => $t->purpose ?? '',
            'usageLocation' => $t->usage_location,
            'borrowDate' => $t->borrow_date ? $t->borrow_date->toIso8601String() : null,
            'returnDate' => $t->return_date ? $t->return_date->toIso8601String() : null,
            'items' => $t->items->map(fn($i) => [
                'itemId' => $i->item_id ? (string) $i->item_id : '',
                'name' => $i->name,
                'quantity' => (int) $i->quantity,
                'category' => $i->category ?? '',
                'specification' => $i->inventoryItem?->specification,
                // Photo comes from the inventory item (walk-in lines don't store one).
                'picture' => $i->inventoryItem?->picture,
                'inspectionStatus' => $i->inspection_status,
                // Inspection details (null until the item has been inspected).
                'inspectionNotes' => $i->inspection_notes ?? null,
                'replacementQuantity' => $i->replacement_quantity !== null ? (int) $i->replacement_quantity : null,
                'dueDate' => $i->due_date ? $i->due_date->toIso8601String() : null,
                'additionalReturned' => (int) ($i->additional_returned ?? 0),
            ])->values()->toArray(),
            'status' => $t->status,
            'returnedAt' => $t->returned_at ? $t->returned_at->toIso8601String() : null,
            'notes' => $t->notes,
            'recordedBy' => $t->creator ? trim($t->creator->first_name . ' ' . $t->creator->last_name) : null,
            'recordedByRole' => $t->creator?->role,
            'returnedBy' => $t->returned_by && $t->returner ? trim($t->returner->first_name . ' ' . $t->returner->last_name) : null,
            'returnedByRole' => $t->returned_by ? $t->returner?->role : null,
            'createdAt' => $t->created_at->toIso8601String(),
        ];
    }

    /**
     * Whether the inspection-detail columns exist yet. Lets returns keep working
     * (status only) on a database that has not run the 2026_09_12 migration.
     */
    private function hasInspectionDetailColumns(): bool
    {
        static $has = null;
        return $has ??= \Illuminate\Support\Facades\Schema::hasColumn('walk_in_transaction_items', 'inspection_notes');
    }

    /**
     * Instructors see only walk-ins tagged with a class they teach (walk-ins
     * store the class's code) and the ones they recorded themselves.
     */
    public static function scopeForViewer($query, $user)
    {
        if ($user && $user->role === 'instructor') {
            $codes = DB::table('class_codes')
                ->whereIn('id', DB::table('class_code_instructor')->where('user_id', $user->id)->select('class_code_id'))
                ->pluck('code')->filter()->values()->all();
            $query->where(fn ($q) => $q->where('created_by', $user->id)->orWhereIn('class_code', $codes));
        }
        return $query;
    }

    /** False until the returned_by migration has run. */
    private static function tracksReturner(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasColumn('walk_in_transactions', 'returned_by');
    }

    /** False until the walk-in replacement cases migration has run. */
    private static function tracksCases(): bool
    {
        static $ready = null;
        return $ready ??= Schema::hasColumn('replacement_obligations', 'walk_in_transaction_id');
    }

    private function generateReference(): string
    {
        do {
            $reference = 'W-' . strtoupper(substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(6))), 0, 6));
        } while (WalkInTransaction::where('reference', $reference)->exists());
        return $reference;
    }

    /**
     * GET /api/walk-in-transactions
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, self::VIEW_ROLES)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $query = self::scopeForViewer(WalkInTransaction::with(['items.inventoryItem', 'creator', 'returner', 'student'])->orderBy('created_at', 'desc'), $user);

        if ($request->filled('status') && in_array($request->status, ['borrowed', 'returned', 'missing', 'resolved'])) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(student_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(student_identifier) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(reference) LIKE ?', [$like]);
            });
        }

        $limit = $request->integer('limit', 500);
        $transactions = $query->take($limit)->get();

        return response()->json([
            'walkIns' => $transactions->map(fn($t) => $this->transform($t)),
            'total' => $transactions->count(),
        ]);
    }

    /**
     * POST /api/walk-in-transactions
     */
    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, self::MANAGE_ROLES)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $validator = Validator::make($request->all(), [
            'studentName' => 'required|string|max:255',
            'studentId' => 'nullable|string|max:255',
            'studentUserId' => 'nullable|integer|exists:users,id',
            'email' => 'nullable|string|max:255',
            'classCode' => 'nullable|string|max:255',
            'purpose' => 'nullable|string',
            'usageLocation' => 'nullable|in:school,outdoor',
            'borrowDate' => 'nullable|date',
            'returnDate' => 'required|date|after_or_equal:' . ($request->filled('borrowDate') ? 'borrowDate' : 'today'),
            'items' => 'required|array|min:1',
            'items.*.itemId' => 'nullable',
            'items.*.name' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.category' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        // Units per catalog item (free-text items carry no stock).
        $wanted = [];
        foreach ($request->input('items') as $line) {
            if (is_numeric($line['itemId'] ?? null)) {
                $wanted[(int) $line['itemId']] = ($wanted[(int) $line['itemId']] ?? 0) + (int) $line['quantity'];
            }
        }

        try {
            $transaction = DB::transaction(function () use ($request, $user, $wanted) {
                // Lock the items so two checkouts can't take the same units,
                // then make sure the units are on the shelf and not promised
                // to an approved request between now and the return date.
                $items = InventoryItem::whereIn('id', array_keys($wanted))->lockForUpdate()->get()->keyBy('id');
                $from = Carbon::today();
                $until = Carbon::parse($request->input('returnDate'))->startOfDay();
                $dates = [];
                for ($d = $from->copy(); $d->lte($until) && count($dates) < 62; $d->addDay()) {
                    $dates[] = $d->toDateString();
                }
                $dates = $dates ?: [$from->toDateString()];
                $availability = AvailabilityService::forDates($items->values(), $dates);
                foreach ($wanted as $itemId => $units) {
                    $item = $items[$itemId] ?? null;
                    if (!$item) {
                        throw new \DomainException('An item in this checkout is no longer in the inventory.');
                    }
                    $onShelf = max(0, (int) $item->quantity) + max(0, (int) $item->donations);
                    $free = $onShelf;
                    foreach ($availability[$itemId] ?? [] as $day) {
                        $free = min($free, $day['free']);
                    }
                    if ($units > $free) {
                        throw new \DomainException($free > 0
                            ? "Only {$free} of {$item->name} can be lent until the return date; the rest are on the shelf for approved requests."
                            : "{$item->name} is not available until the return date.");
                    }
                }

                $walkIn = WalkInTransaction::create([
                    'reference' => $this->generateReference(),
                    'student_id' => $request->input('studentUserId'),
                    'student_name' => $request->input('studentName'),
                    'student_identifier' => $request->input('studentId'),
                    'email' => $request->input('email'),
                    'class_code' => $request->input('classCode'),
                    'purpose' => $request->input('purpose') ?: 'Walk-in checkout',
                    'usage_location' => $request->input('usageLocation', 'school'),
                    'borrow_date' => $request->filled('borrowDate') ? Carbon::parse($request->input('borrowDate')) : Carbon::now(),
                    'return_date' => Carbon::parse($request->input('returnDate')),
                    'status' => 'borrowed',
                    'created_by' => $user->id,
                ]);

                foreach ($request->input('items') as $item) {
                    $itemId = $item['itemId'] ?? null;
                    $walkIn->items()->create([
                        'item_id' => is_numeric($itemId) ? (int) $itemId : null,
                        'name' => $item['name'],
                        'category' => $item['category'] ?? null,
                        'quantity' => (int) $item['quantity'],
                    ]);
                }

                foreach ($wanted as $itemId => $units) {
                    StockLedger::apply($items[$itemId], -$units, 'walk_in_out', [
                        'reason' => 'Walk-in borrowing for ' . $walkIn->student_name,
                        'sourceType' => 'walk_in',
                        'sourceId' => $walkIn->id,
                        'sourceLabel' => $walkIn->reference,
                        'user' => $user,
                    ]);
                }

                return $walkIn->load(['items.inventoryItem', 'creator', 'returner']);
            });

            return response()->json($this->transform($transaction), 201);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } catch (\Exception $e) {
            Log::error('Failed to create walk-in transaction: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to record walk-in transaction'], 500);
        }
    }

    /**
     * POST /api/walk-in-transactions/{reference}/return
     */
    public function markReturned(Request $request, string $reference)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, self::MANAGE_ROLES)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $walkIn = self::scopeForViewer(WalkInTransaction::with(['items.inventoryItem', 'creator', 'returner', 'student']), $user)->where('reference', $reference)->first();
        if (!$walkIn) {
            return response()->json(['error' => 'Walk-in transaction not found'], 404);
        }
        if ($walkIn->status !== 'borrowed') {
            return response()->json(['error' => 'This transaction has already been closed'], 409);
        }

        $validator = Validator::make($request->all(), [
            'status' => 'nullable|in:returned,missing',
            'notes' => 'nullable|string',
            'items' => 'nullable|array',
            'items.*.itemId' => 'nullable',
            'items.*.inspectionStatus' => 'nullable|in:good,damaged,missing',
            // Same inspection details the student return checklist sends.
            'items.*.notes' => 'nullable|string',
            'items.*.replacementQuantity' => 'nullable|integer|min:0',
            'items.*.dueDate' => 'nullable|date',
            'items.*.additionalReturned' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        try {
            DB::transaction(function () use ($request, $walkIn, $user) {
                // Re-read under a lock: a second, simultaneous return must not
                // restock the same units again.
                $locked = WalkInTransaction::where('id', $walkIn->id)->lockForUpdate()->first();
                if (!$locked || $locked->status !== 'borrowed') {
                    throw new \DomainException('This transaction has already been closed');
                }

                $inspections = collect($request->input('items', []))->values()->all();
                $hasIssue = false;

                foreach ($walkIn->items as $item) {
                    // Each inspection answers one line, so two lines of the
                    // same item are each counted.
                    $match = null;
                    foreach ($inspections as $k => $i) {
                        if ((string) ($i['itemId'] ?? '') === (string) ($item->item_id ?? '')) {
                            $match = $i;
                            unset($inspections[$k]);
                            break;
                        }
                    }
                    $status = $match['inspectionStatus'] ?? 'good';
                    $item->inspection_status = $status;
                    if ($match && $this->hasInspectionDetailColumns()) {
                        $item->inspection_notes = $match['notes'] ?? null;
                        $item->replacement_quantity = $status !== 'good' ? ($match['replacementQuantity'] ?? null) : null;
                        $item->due_date = !empty($match['dueDate']) ? Carbon::parse($match['dueDate']) : null;
                        $item->additional_returned = (int) ($match['additionalReturned'] ?? 0);
                    }
                    $item->save();
                    if ($status !== 'good') {
                        $hasIssue = true;
                    }

                    // Usable units go back on the shelf: all of them, less the
                    // damaged or missing ones, plus any extra handed in.
                    if ($item->item_id) {
                        $affected = $status === 'good' ? 0 : min((int) $item->quantity, (int) ($match['replacementQuantity'] ?? $item->quantity));
                        $back = (int) $item->quantity - $affected + (int) ($match['additionalReturned'] ?? 0);
                        if ($back > 0 && InventoryItem::withTrashed()->whereKey($item->item_id)->exists()) {
                            StockLedger::move((int) $item->item_id, $back, 'walk_in_return', [
                                'reason' => 'Walk-in return ' . $walkIn->reference . ': ' . $walkIn->student_name,
                                'sourceType' => 'walk_in',
                                'sourceId' => $walkIn->id,
                                'sourceLabel' => $walkIn->reference,
                                'user' => $user,
                            ]);
                        }

                        // Damaged or missing pieces are owed back, like on a
                        // request: one replacement case per line.
                        if ($affected > 0 && self::tracksCases()) {
                            ReplacementCases::open([
                                'walk_in_transaction_id' => $walkIn->id,
                                'student_id' => $walkIn->student_id,
                                'borrower_name' => $walkIn->student_name,
                                'item_id' => $item->item_id,
                                'item_name' => $item->name,
                                'item_category' => $item->category,
                                'quantity' => $affected,
                                'type' => $status,
                                'status' => 'pending',
                                'amount' => $affected,
                                'amount_paid' => 0,
                                'resolution_type' => 'replacement',
                                'incident_date' => Carbon::now(),
                                'incident_notes' => ($match['notes'] ?? null) ?: 'Damaged or missing when the walk-in came back.',
                                'due_date' => !empty($match['dueDate']) ? Carbon::parse($match['dueDate']) : Carbon::now()->addDays(7),
                                'created_by' => $user->id,
                            ], $user);
                        }
                    }
                }

                // Explicit status wins; otherwise derive from inspections.
                $finalStatus = $request->input('status') ?: ($hasIssue ? 'missing' : 'returned');
                $walkIn->status = $finalStatus;
                $walkIn->returned_at = Carbon::now();
                if (self::tracksReturner()) {
                    $walkIn->returned_by = $user->id;
                }
                if ($request->filled('notes')) {
                    $walkIn->notes = $request->input('notes');
                }
                $walkIn->save();
            });

            return response()->json($this->transform($walkIn->fresh(['items.inventoryItem', 'creator', 'returner'])));
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } catch (\Exception $e) {
            Log::error('Failed to process walk-in return: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to process return'], 500);
        }
    }
}

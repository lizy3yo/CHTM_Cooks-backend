<?php

namespace App\Http\Controllers;

use App\Services\StockLedger;
use Illuminate\Http\Request;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\InventoryActivityLog;
use App\Models\DeletedInventoryItem;
use App\Models\DeletedInventoryCategory;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Carbon\Carbon;
use DB;
use App\Services\StorageService;
use App\Services\AvailabilityService;
use App\Services\DeltaQuery;
use App\Services\ChangeSignatures;
use App\Services\StreamService;

class InventoryController extends Controller
{
    /** Units out on walk-ins per item, read once per request. */
    private ?array $walkInsOut = null;

    /** Item detail fields: API name => column. */
    private const DETAIL_FIELDS = [
        'reorderLevel' => 'reorder_level',
        'location' => 'location',
        'unit' => 'unit',
        'itemCode' => 'item_code',
        'acquiredAt' => 'acquired_at',
        'supplier' => 'supplier',
    ];

    private function detailRules(?int $itemId = null): array
    {
        return [
            'reorderLevel' => 'nullable|integer|min:0|max:100000',
            'location' => 'nullable|string|max:120',
            'unit' => 'nullable|string|max:30',
            'itemCode' => 'nullable|string|max:40|unique:inventory_items,item_code' . ($itemId ? ',' . $itemId : ''),
            'acquiredAt' => 'nullable|date',
            'supplier' => 'nullable|string|max:160',
        ];
    }

    private function detailData(Request $request): array
    {
        $data = [];
        foreach (self::DETAIL_FIELDS as $key => $column) {
            if ($request->has($key)) {
                $value = $request->input($key);
                $data[$column] = ($value === '' ? null : (is_string($value) ? trim($value) : $value));
            }
        }
        return $data;
    }

    /**
     * Helper to log activities in audit trail
     */
    private function logActivity($action, $entityType, $entityId, $entityName, $changes = null, $metadata = null)
    {
        $user = auth()->user();
        if (!$user) {
            return;
        }

        InventoryActivityLog::create([
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'entity_name' => $entityName,
            'user_id' => $user->id,
            'user_name' => $user->first_name . ' ' . $user->last_name,
            'user_role' => $user->role,
            'changes' => $changes,
            'metadata' => $metadata,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'timestamp' => Carbon::now(),
        ]);
    }

    /**
     * Transform Item to frontend representation
     * @param InventoryItem|\stdClass $item
     * @param array|null $availability  date => figures, from AvailabilityService
     * @param int|null $released  units out on loan; looked up when not supplied
     * @return array
     */
    private function transformItem($item, ?array $availability = null, ?int $released = null)
    {
        $released ??= $this->releasedCounts([(int) $item->id])[(int) $item->id] ?? 0;

        $available = (int) (($item->quantity ?? 0) + ($item->donations ?? 0));

        return [
            'id' => (string) $item->id,
            'name' => $item->name,
            'category' => $item->category,
            'categoryId' => $item->category_id ? (string) $item->category_id : null,
            'specification' => $item->specification,
            'toolsOrEquipment' => $item->tools_or_equipment,
            'picture' => $item->picture,
            'quantity' => (int) $item->quantity,
            'donations' => (int) $item->donations,
            // Units handed over that stock could not account for; awaiting reconciliation.
            'stockDiscrepancy' => (int) ($item->stock_discrepancy ?? 0),
            'eomCount' => (int) $item->eom_count,
            'released' => $released,
            'available' => $available,
            'currentCount' => $available + $released, // Total stock = in storage + released
            'underRepair' => (int) ($item->under_repair ?? 0),
            'disposed' => (int) ($item->disposed ?? 0),
            'reorderLevel' => $item->reorder_level !== null ? (int) $item->reorder_level : null,
            // in | low | out (see StockLedger::level)
            'stockStatus' => StockLedger::level($available, $available + $released, $item->reorder_level !== null ? (int) $item->reorder_level : null),
            'location' => $item->location ?? null,
            'unit' => $item->unit ?? null,
            'itemCode' => $item->item_code ?? null,
            'acquiredAt' => !empty($item->acquired_at) ? Carbon::parse($item->acquired_at)->toDateString() : null,
            'supplier' => $item->supplier ?? null,
            'variance' => (int) ($available - ($item->eom_count ?? 0)),
            'description' => $item->description,
            'status' => $item->status,
            'unitPrice' => $item->unit_price ? (float) $item->unit_price : null,
            'isrequired' => (bool) $item->is_required,
            'maxQuantityPerRequest' => $item->max_quantity_per_request,
            'archived' => (bool) $item->archived,
            // Per-date availability, present only when the caller asked for dates.
            // `available` above is shelf stock right now and cannot answer
            // "can this be borrowed on Thursday?".
            'availability' => $availability,
            'createdAt' => $item->created_at->toIso8601String(),
            'updatedAt' => $item->updated_at->toIso8601String(),
        ];
    }

    /**
     * Units of each item currently out, from requests and walk-ins, in one
     * grouped query each.
     *
     * @param int[] $itemIds
     * @return array<int, int>  item id => units released
     */
    private function releasedCounts(array $itemIds): array
    {
        if (empty($itemIds)) {
            return [];
        }

        // Walk-ins are out too (read once per request, not per item).
        $this->walkInsOut ??= \App\Models\WalkInTransactionItem::whereNotNull('item_id')
            ->whereIn('walk_in_transaction_id', \App\Models\WalkInTransaction::where('status', 'borrowed')->select('id'))
            ->selectRaw('item_id, SUM(quantity) as total')->groupBy('item_id')
            ->pluck('total', 'item_id')->map(fn ($v) => (int) $v)->toArray();

        $released = \App\Models\BorrowRequestItem::query()
            ->whereIn('item_id', $itemIds)
            ->whereHas('borrowRequest', function ($q) {
                $q->whereIn('status', ['borrowed', 'pending_return', 'pending_appeal']);
            })
            ->groupBy('item_id')
            ->selectRaw('item_id, SUM(quantity) as released')
            ->pluck('released', 'item_id')
            ->mapWithKeys(fn ($total, $id) => [(int) $id => (int) $total])
            ->all();

        foreach ($itemIds as $id) {
            $walkIns = $this->walkInsOut[(int) $id] ?? 0;
            if ($walkIns > 0) {
                $released[(int) $id] = ($released[(int) $id] ?? 0) + $walkIns;
            }
        }

        return $released;
    }

    /**
     * Transform a list of items. Loan counts are read for the whole list at
     * once — reading them per item cost one query per row, which made a
     * 200-item catalog page take several seconds.
     *
     * @param \Illuminate\Support\Collection $items
     * @param array $availability  item id => (date => figures)
     */
    private function transformItems($items, array $availability = []): \Illuminate\Support\Collection
    {
        $released = $this->releasedCounts($items->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $items->map(fn ($item) => $this->transformItem(
            $item,
            $availability[(int) $item->id] ?? null,
            $released[(int) $item->id] ?? 0
        ))->values();
    }

    /**
     * Parse a `dates=YYYY-MM-DD,YYYY-MM-DD` parameter into validated days.
     *
     * @return string[]
     */
    private function requestedDates(Request $request): array
    {
        $raw = trim((string) $request->input('dates', ''));
        if ($raw === '') {
            return [];
        }

        $dates = [];
        foreach (array_slice(explode(',', $raw), 0, 7) as $candidate) {
            $candidate = trim($candidate);
            try {
                $dates[] = Carbon::parse($candidate)->toDateString();
            } catch (\Exception $e) {
                // Ignore unparseable days rather than failing the whole catalog.
                continue;
            }
        }

        return array_values(array_unique($dates));
    }

    /**
     * Transform Category to frontend representation
     * @param InventoryCategory|\stdClass $category
     * @return array
     */
    private function transformCategory($category)
    {
        return [
            'id' => (string) $category->id,
            'name' => $category->name,
            'description' => $category->description,
            'picture' => $category->picture,
            'itemCount' => (int) $category->item_count,
            'archived' => (bool) $category->archived,
            'createdAt' => $category->created_at->toIso8601String(),
            'updatedAt' => $category->updated_at->toIso8601String(),
        ];
    }

    // ==========================================
    // CATALOG (public read-only unified endpoint)
    // ==========================================

    /**
     * GET /api/inventory/catalog
     *
     * Unified, read-only catalog endpoint consumed by the student borrow flow.
     * Returns paginated items together with all active categories and a
     * summary block in a single request, matching the CatalogResponse contract.
     *
     * Query parameters:
     *   search       – full-text filter on name / specification
     *   category     – category name (case-insensitive)
     *   availability – all | available | borrowed | maintenance | outofstock
     *   required     – all | required
     *   sortBy       – name | category | availability | recent | updated
     *   page         – 1-based page index (default 1)
     *   limit        – items per page (default 50, max 200)
     */
    public function getCatalog(Request $request)
    {
        // ── Parameters ──────────────────────────────────────────────────────
        $search       = $request->input('search');
        $category     = $request->input('category');
        $availability = $request->input('availability', 'all');
        $required     = $request->input('required', 'all');
        $sortBy       = $request->input('sortBy', 'name');
        $page         = max(1, (int) $request->input('page', 1));
        $limit        = min(200, max(1, (int) $request->input('limit', 50)));

        // ── Items query ──────────────────────────────────────────────────────
        $query = InventoryItem::query()->where('archived', false);

        // Availability filter (was accepted but never applied).
        if ($availability === 'available') {
            $query->whereRaw('(COALESCE(quantity, 0) + COALESCE(donations, 0)) > 0');
        } elseif ($availability === 'outofstock') {
            $query->whereRaw('(COALESCE(quantity, 0) + COALESCE(donations, 0)) <= 0');
        } elseif ($availability === 'maintenance') {
            $query->where('under_repair', '>', 0);
        } elseif ($availability === 'borrowed') {
            $query->whereIn('id', \App\Models\BorrowRequestItem::whereHas('borrowRequest', fn ($q) => $q->whereIn('status', \App\Models\BorrowRequest::OUT_STATUSES))->select('item_id'));
        }

        if ($search) {
            $searchVal = trim((string) $search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            // The catalog is searched by what an item is called and described
            // as. Items carry no code, so a number is just more text to match.
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(specification) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(description) LIKE ?', [$like]);
            });
        }

        if ($category && $category !== 'all') {
            $catLike = '%' . mb_strtolower(trim((string) $category)) . '%';
            $query->whereRaw('LOWER(category) LIKE ?', [$catLike]);
        }

        if ($required === 'required') {
            $query->where('is_required', true);
        }

        // Sorting
        match ($sortBy) {
            'category'     => $query->orderBy('category')->orderBy('name'),
            'recent'       => $query->orderByDesc('created_at'),
            'updated'      => $query->orderByDesc('updated_at'),
            default        => $query->orderBy('name'),
        };

        // Same contract as getItems: total covers everything, `since` narrows rows.
        ['total' => $totalItems, 'isDelta' => $isDelta] = DeltaQuery::apply($query, $request);

        $items = $query->skip(($page - 1) * $limit)->take($limit)->get();

        // ── Categories (all active) ───────────────────────────────────────────
        $categories = InventoryCategory::where('archived', false)->orderBy('name')->get();

        // ── Per-date availability (only when asked for) ───────────────────────
        $dates = $this->requestedDates($request);
        $availability = $dates ? AvailabilityService::forDates($items, $dates) : [];

        // ── Response ─────────────────────────────────────────────────────────
        return response()->json([
            'categories' => $categories->map(fn ($c) => $this->transformCategory($c))->values(),
            'items'      => $this->transformItems($items, $availability),
            'total'      => $totalItems,
            'page'       => $page,
            'limit'      => $limit,
            'pages'      => $limit > 0 ? (int) ceil($totalItems / $limit) : 1,
            'summary'    => [
                'totalItems'          => InventoryItem::where('archived', false)->count(),
                'categoriesCount'     => $categories->count(),
                'filteredItemsCount'  => $totalItems,
            ],
            'dates'      => $dates,
            'isDelta'    => $isDelta,
            'syncedAt'   => now()->toIso8601String(),
            'meta'       => [
                'userRole'  => $request->user()?->role,
                'timestamp' => now()->toIso8601String(),
                'cached'    => false,
            ],
        ]);
    }

    // ==========================================
    // CATEGORIES CRUD
    // ==========================================

    public function getCategories(Request $request)
    {
        $query = InventoryCategory::query();

        if (!$request->boolean('includeArchived', false)) {
            $query->where('archived', false);
        }

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(description) LIKE ?', [$like]);
            });
        }

        $categories = $query->orderBy('name')->get();

        return response()->json([
            'categories' => $categories->map(fn($c) => $this->transformCategory($c)),
            'total' => $categories->count()
        ]);
    }

    public function createCategory(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'picture' => StorageService::imageUrlRules(),
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();

        $category = InventoryCategory::create([
            'name' => $request->name,
            'description' => $request->description,
            'picture' => $request->picture,
            'item_count' => 0,
            'archived' => false,
            'created_by' => $user->id,
        ]);

        $this->logActivity('category_created', 'category', $category->id, $category->name);

        return response()->json($this->transformCategory($category), 201);
    }

    public function updateCategory(Request $request, $id)
    {
        $category = InventoryCategory::find($id);
        if (!$category) {
            return response()->json(['error' => 'Category not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            // An unchanged picture is kept as is; a new one must be one of our uploads.
            'picture' => $request->input('picture') === $category->picture ? 'nullable|string' : StorageService::imageUrlRules(),
            'archived' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        $oldData = $category->toArray();

        $category->fill($request->only(['name', 'description', 'picture', 'archived']));
        $category->updated_by = $user->id;
        $category->save();

        // Items keep the category's name too (filters and lists read it), so a
        // rename carries over to them, including any in the recycle bin.
        if ($category->wasChanged('name')) {
            InventoryItem::withTrashed()->where('category_id', $category->id)->update(['category' => $category->name]);
        }

        // Calculate changes
        $changes = [];
        foreach ($request->only(['name', 'description', 'picture', 'archived']) as $key => $value) {
            if (isset($oldData[$key]) && $oldData[$key] != $category->$key) {
                $changes[] = [
                    'field' => $key,
                    'oldValue' => $oldData[$key],
                    'newValue' => $category->$key
                ];
            }
        }

        $action = $request->has('archived') && $request->archived ? 'category_archived' : 'category_updated';
        $this->logActivity($action, 'category', $category->id, $category->name, $changes);

        return response()->json($this->transformCategory($category));
    }

    public function deleteCategory(Request $request, $id)
    {
        $category = InventoryCategory::find($id);
        if (!$category) {
            return response()->json(['error' => 'Category not found'], 404);
        }

        $user = auth()->user();
        $reason = $request->input('reason', 'None provided');

        // Copy to deleted categories table
        DeletedInventoryCategory::create([
            'original_id' => $category->id,
            'category_data' => $category->toArray(),
            'deleted_by' => $user->id,
            'deleted_by_name' => $user->first_name . ' ' . $user->last_name,
            'deleted_by_role' => $user->role,
            'deleted_at' => Carbon::now(),
            'scheduled_deletion' => Carbon::now()->addDays(30),
            'reason' => $reason,
            'ip_address' => $request->ip(),
        ]);

        $this->logActivity('category_deleted', 'category', $category->id, $category->name, null, ['reason' => $reason]);

        // Soft delete items inside this category too
        $items = InventoryItem::where('category_id', $category->id)->get();
        foreach ($items as $item) {
            /** @var InventoryItem $item */
            DeletedInventoryItem::create([
                'original_id' => $item->id,
                'item_data' => $item->toArray(),
                'deleted_by' => $user->id,
                'deleted_by_name' => $user->first_name . ' ' . $user->last_name,
                'deleted_by_role' => $user->role,
                'deleted_at' => Carbon::now(),
                'scheduled_deletion' => Carbon::now()->addDays(30),
                'reason' => 'Parent category deleted: ' . $reason,
                'ip_address' => $request->ip(),
            ]);
            $this->logActivity('item_deleted', 'item', $item->id, $item->name, null, ['reason' => 'Parent category deleted: ' . $reason]);
            $item->delete(); // Soft delete using softDeletes
        }

        $category->delete();

        return response()->json(['success' => true, 'message' => 'Category and its items deleted successfully']);
    }

    // ==========================================
    // ITEMS CRUD
    // ==========================================

    public function getItems(Request $request)
    {
        $query = InventoryItem::query();

        if (!$request->boolean('includeArchived', false)) {
            $query->where('archived', false);
        }

        if ($request->filled('category')) {
            $categoryVal = trim($request->category);
            $query->where('category', $categoryVal);
        }



        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $driver = DB::connection()->getDriverName();
            $cast = $driver === 'pgsql' ? 'TEXT' : 'CHAR';

            $query->where(function ($q) use ($like, $searchVal, $cast) {
                $q->whereRaw('LOWER(name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(specification) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(description) LIKE ?', [$like])
                  ->orWhereRaw("CAST(id AS {$cast}) LIKE ?", [$like]);
            });
        }

        // `since` narrows this to rows the caller has not seen; `total` still
        // describes the whole visible set so the client can detect deletions.
        ['total' => $total, 'isDelta' => $isDelta] = DeltaQuery::apply($query, $request);
        $limit = max(1, $request->integer('limit', 10));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $items = $query->orderBy('name')
                       ->skip(($page - 1) * $limit)
                       ->take($limit)
                       ->get();

        // Per-date availability powers the date picker on the inventory pages.
        $dates = $this->requestedDates($request);
        $availability = $dates ? AvailabilityService::forDates($items, $dates) : [];

        return response()->json([
            'items' => $this->transformItems($items, $availability),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages,
            'dates' => $dates,
            'isDelta' => $isDelta,
            'syncedAt' => now()->toIso8601String()
        ]);
    }

    /**
     * POST /api/inventory/items/{id}/reconcile-stock
     *
     * Clear a recorded shortfall once a custodian has physically counted the
     * item. Optionally corrects the on-hand quantity at the same time, since a
     * discrepancy usually means the recorded count was wrong to begin with.
     */
    public function reconcileStock(Request $request, $id)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, ['custodian', 'admin', 'superadmin'])) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $validator = Validator::make($request->all(), [
            'countedQuantity' => 'nullable|integer|min:0',
            'notes' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $item = InventoryItem::find($id);
        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        $clearedShortfall = (int) ($item->stock_discrepancy ?? 0);
        // Any equipment can be recounted; only an empty "fix" has nothing to do.
        if ($clearedShortfall === 0 && !$request->filled('countedQuantity')) {
            return response()->json(['error' => 'Type how many pieces you counted on the shelf.'], 400);
        }

        $previousQuantity = (int) $item->quantity;

        if ($request->filled('countedQuantity')) {
            // The count is everything on the shelf, donated pieces included.
            $counted = (int) $request->countedQuantity;
            $donated = min((int) $item->donations, $counted);
            StockLedger::setCount($item->id, $counted - $donated, $donated, 'reconcile', [
                'reason' => trim('Counted on the shelf. ' . (string) $request->input('notes', '')),
                'user' => $user,
            ]);
            $item->refresh();
        }

        $item->stock_discrepancy = 0;
        $item->save();

        $this->logActivity(
            'stock_reconciled',
            'item',
            $item->id,
            $item->name,
            [
                'clearedShortfall' => $clearedShortfall,
                'quantityBefore' => $previousQuantity,
                'quantityAfter' => (int) $item->quantity,
            ],
            ['notes' => $request->input('notes')]
        );

        return response()->json($this->transformItem($item));
    }

    /**
     * POST /api/inventory/items/{id}/adjust — change stock by an amount.
     * Body: change (non-zero integer), reason, type (adjustment |
     * confidential_out | confidential_return).
     */
    public function adjustStock(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'change' => 'required|integer|not_in:0',
            'reason' => 'required|string|min:3|max:500',
            'type' => 'nullable|in:adjustment,confidential_out,confidential_return',
            'reference' => 'nullable|string|max:64',
        ], [
            'reason.required' => 'Please give a reason for this count change.',
            'change.not_in' => 'Enter how many units to add or remove.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first(), 'details' => $validator->errors()], 400);
        }

        $item = InventoryItem::find($id);
        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        $change = (int) $request->change;
        $onShelf = (int) $item->quantity + (int) $item->donations;
        if ($change < 0 && -$change > $onShelf) {
            return response()->json(['error' => "Only {$onShelf} " . ($onShelf === 1 ? 'unit is' : 'units are') . " on the shelf."], 422);
        }

        $type = $request->input('type', 'adjustment');
        $result = StockLedger::move($item->id, $change, $type, [
            'reason' => $request->reason,
            'sourceType' => $type === 'adjustment' ? 'manual' : 'confidential',
            'sourceId' => $request->input('reference'),
            'sourceLabel' => $request->input('reference'),
        ]);

        return response()->json($this->transformItem($result['item']->fresh()));
    }

    /**
     * POST /api/inventory/items/{id}/condition — send units for repair, bring
     * them back, or write them off. Body: action, units, reason.
     */
    public function changeCondition(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'action' => 'required|in:to_repair,from_repair,dispose_shelf,dispose_repair',
            'units' => 'required|integer|min:1|max:100000',
            'reason' => 'required|string|min:3|max:500',
        ], [
            'reason.required' => 'Please say why (for example: cracked handle, sent to the welder).',
            'units.min' => 'Enter at least one unit.',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first(), 'details' => $validator->errors()], 400);
        }
        if (!InventoryItem::whereKey($id)->exists()) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        try {
            $result = StockLedger::condition((int) $id, $request->action, (int) $request->units, trim($request->reason), [
                'sourceType' => 'condition',
            ]);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($this->transformItem($result['item']->fresh()));
    }

    /**
     * GET /api/inventory/items/{id}/movements — the item's stock card: every
     * change to its count, newest first.
     */
    public function getItemMovements(Request $request, $id)
    {
        $limit = min(500, max(1, (int) $request->query('limit', 200)));
        $rows = DB::table('stock_movements')->where('item_id', $id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();

        $movements = $rows->map(fn ($m) => StockLedger::transform($m))->values()->all();
        if (\App\Services\InstructorPrivacy::applies(auth()->user())) {
            $movements = \App\Services\InstructorPrivacy::movements($movements, auth()->user());
        }
        return response()->json(['movements' => $movements]);
    }

    /** A date from the query string, or null when it is missing or unreadable. */
    private static function queryDate(Request $request, string $key): ?Carbon
    {
        if (!$request->filled($key)) return null;
        try {
            return Carbon::parse((string) $request->query($key, $request->input($key)));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * GET /api/inventory/movements — all stock movements in a period.
     * Query: from, to (dates), type, itemId, category, limit.
     */
    public function getMovements(Request $request)
    {
        $from = self::queryDate($request, 'from')?->startOfDay() ?? Carbon::now()->startOfMonth();
        $to = self::queryDate($request, 'to')?->endOfDay() ?? Carbon::now()->endOfDay();
        $limit = min(5000, max(1, (int) $request->query('limit', 2000)));

        $query = DB::table('stock_movements as m')
            ->leftJoin('inventory_items as i', 'i.id', '=', 'm.item_id')
            ->whereBetween('m.created_at', [$from, $to])
            ->select('m.*', 'i.category as item_category', 'i.picture as item_picture');
        if ($request->filled('type')) {
            $query->whereIn('m.type', explode(',', (string) $request->query('type')));
        }
        if ($request->filled('itemId')) {
            $query->where('m.item_id', (int) $request->query('itemId'));
        }
        if ($request->filled('category')) {
            $query->where('i.category', $request->query('category'));
        }
        $rows = $query->orderByDesc('m.created_at')->orderByDesc('m.id')->limit($limit)->get();

        $movements = $rows->map(fn ($m) => StockLedger::transform($m) + [
            'category' => $m->item_category,
            'picture' => $m->item_picture,
        ])->values()->all();
        if (\App\Services\InstructorPrivacy::applies(auth()->user())) {
            $movements = \App\Services\InstructorPrivacy::movements($movements, auth()->user());
        }

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'types' => StockLedger::TYPES,
            'movements' => $movements,
        ]);
    }

    public function getItemById($id)
    {
        $item = InventoryItem::find($id);
        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }
        return response()->json($this->transformItem($item));
    }

    public function createItem(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'category' => 'required|string',
            'categoryId' => 'nullable|integer|exists:inventory_categories,id',
            'specification' => 'nullable|string',
            'toolsOrEquipment' => 'nullable|string',
            'picture' => StorageService::imageUrlRules(),
            'quantity' => 'required|integer|min:0',
            'donations' => 'nullable|integer|min:0',
            'eomCount' => 'nullable|integer|min:0',
            'isrequired' => 'nullable|boolean',
            'maxQuantityPerRequest' => 'nullable|integer|min:1',
            'unitPrice' => 'nullable|numeric|min:0',
        ] + $this->detailRules());

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();

        // Calculate stock
        $quantity = $request->integer('quantity', 0);
        $donations = $request->integer('donations', 0);
        $totalStock = $quantity + $donations;

        $item = InventoryItem::create([
            'name' => $request->name,
            'category' => $request->category,
            'category_id' => $request->categoryId,
            'specification' => $request->specification,
            'tools_or_equipment' => $request->toolsOrEquipment ?? '',
            'picture' => $request->picture,
            'quantity' => $quantity,
            'donations' => $donations,
            'eom_count' => $request->integer('eomCount', $totalStock),
            'is_required' => $request->boolean('isrequired', false),
            'max_quantity_per_request' => $request->maxQuantityPerRequest,
            'unit_price' => $request->unitPrice,
            'created_by' => $user->id,
        ] + $this->detailData($request));

        // Increment category count
        if ($item->category_id) {
            InventoryCategory::where('id', $item->category_id)->increment('item_count');
        }

        $this->logActivity('item_created', 'item', $item->id, $item->name);
        StockLedger::opening($item, 'item_created', ['reason' => 'Starting count']);

        return response()->json($this->transformItem($item), 201);
    }

    public function updateItem(Request $request, $id)
    {
        $item = InventoryItem::find($id);
        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        // Instructors edit only the descriptive details, never counts or settings.
        if (auth()->user()?->role === 'instructor') {
            $allowed = ['name', 'category', 'categoryId', 'specification', 'description'];
            if (array_diff(array_keys($request->all()), $allowed)) {
                return response()->json(['error' => 'Instructors can change only the name, category, specification and description.'], 403);
            }
        }

        $validator = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:255',
            'category' => 'sometimes|required|string',
            'categoryId' => 'nullable|integer|exists:inventory_categories,id',
            'specification' => 'nullable|string',
            'description' => 'nullable|string',
            'toolsOrEquipment' => 'sometimes|nullable|string',
            // An unchanged picture is kept as is; a new one must be one of our uploads.
            'picture' => $request->input('picture') === $item->picture ? 'nullable|string' : StorageService::imageUrlRules(),
            'quantity' => 'sometimes|required|integer|min:0',
            'donations' => 'nullable|integer|min:0',
            'eomCount' => 'nullable|integer|min:0',
            'isrequired' => 'sometimes|boolean',
            'maxQuantityPerRequest' => 'nullable|integer|min:1',
            'unitPrice' => 'nullable|numeric|min:0',
            'archived' => 'sometimes|boolean',
            'adjustmentType' => 'nullable|string|in:add,subtract',
            'adjustmentReason' => 'nullable|string',
        ] + $this->detailRules((int) $id));

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        $oldData = $item->toArray();

        // If category is changing, handle category counts
        $oldCategoryId = $item->category_id;
        $newCategoryId = $request->input('categoryId', $oldCategoryId);

        // Map inputs
        $updateData = [];
        if ($request->has('name')) $updateData['name'] = $request->name;
        if ($request->has('category')) $updateData['category'] = $request->category;
        if ($request->has('categoryId')) $updateData['category_id'] = $request->categoryId;
        if ($request->has('specification')) $updateData['specification'] = $request->specification;
        if ($request->has('description')) $updateData['description'] = $request->description;
        // Keep the category name in step when only the id is sent.
        if ($request->filled('categoryId') && !$request->has('category')) {
            $categoryName = InventoryCategory::where('id', $request->categoryId)->value('name');
            if ($categoryName !== null) $updateData['category'] = $categoryName;
        }
        if ($request->has('toolsOrEquipment')) $updateData['tools_or_equipment'] = $request->toolsOrEquipment ?? '';
        if ($request->has('picture')) $updateData['picture'] = $request->picture;
        // Counts change only through the stock ledger (below).
        $newQuantity = $request->has('quantity') ? (int) $request->quantity : null;
        $newDonations = $request->has('donations') && $request->donations !== null ? (int) $request->donations : null;
        if ($request->has('eomCount')) $updateData['eom_count'] = $request->eomCount;
        if ($request->has('isrequired')) $updateData['is_required'] = $request->isrequired;
        if ($request->has('maxQuantityPerRequest')) $updateData['max_quantity_per_request'] = $request->maxQuantityPerRequest;
        if ($request->has('unitPrice')) $updateData['unit_price'] = $request->unitPrice;
        if ($request->has('archived')) $updateData['archived'] = $request->archived;
        $updateData += $this->detailData($request);



        $item->update($updateData);
        $item->updated_by = $user->id;
        $item->save();

        // A count change with a reason is a deliberate adjustment; without one
        // it is a plain edit (and shows as unexplained in the monthly check).
        $countEdit = null;
        if (($newQuantity !== null && $newQuantity !== (int) $oldData['quantity'])
            || ($newDonations !== null && $newDonations !== (int) $oldData['donations'])) {
            $reason = trim((string) $request->input('adjustmentReason', ''));
            $countEdit = StockLedger::setCount($item->id, $newQuantity, $newDonations, $reason !== '' ? 'adjustment' : 'edit', [
                'reason' => $reason ?: null,
                'user' => $user,
            ]);
            $item->refresh();
            if ($reason === '') {
                foreach (['quantity' => $newQuantity, 'donations' => $newDonations] as $field => $value) {
                    if ($value !== null && $value !== (int) $oldData[$field]) {
                        $updateData[$field] = $value;
                    }
                }
            }
        }

        // Adjust category counts if needed
        if ($oldCategoryId != $newCategoryId) {
            if ($oldCategoryId) {
                InventoryCategory::where('id', $oldCategoryId)->decrement('item_count');
            }
            if ($newCategoryId) {
                InventoryCategory::where('id', $newCategoryId)->increment('item_count');
            }
        }

        // Calculate changes
        $changes = [];
        foreach ($updateData as $key => $value) {
            $dbKey = ($key === 'is_required') ? 'is_required' : (($key === 'tools_or_equipment') ? 'tools_or_equipment' : (($key === 'max_quantity_per_request') ? 'max_quantity_per_request' : (($key === 'category_id') ? 'category_id' : (($key === 'unit_price') ? 'unit_price' : (($key === 'eom_count') ? 'eom_count' : $key)))));
            if (isset($oldData[$dbKey]) && $oldData[$dbKey] != $item->$dbKey) {
                $changes[] = [
                    'field' => $key,
                    'oldValue' => $oldData[$dbKey],
                    'newValue' => $item->$dbKey
                ];
            }
        }

        $action = $request->boolean('archived') ? 'item_archived' : 'item_updated';
        $metadata = [];
        // Count adjustments are logged by the stock ledger; this records the
        // other field changes.
        if ($changes || $action === 'item_archived' || !$countEdit) {
            $this->logActivity($action, 'item', $item->id, $item->name, $changes, $metadata);
        }

        return response()->json($this->transformItem($item));
    }

    public function deleteItem(Request $request, $id)
    {
        $item = InventoryItem::find($id);
        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        if ($blocked = $this->deleteBlocker($item)) {
            return response()->json(['error' => $blocked, 'code' => 'IN_USE'], 409);
        }

        $user = auth()->user();
        $reason = $request->input('reason', 'None provided');

        // Copy to deleted inventory items
        DeletedInventoryItem::create([
            'original_id' => $item->id,
            'item_data' => $item->toArray(),
            'deleted_by' => $user->id,
            'deleted_by_name' => $user->first_name . ' ' . $user->last_name,
            'deleted_by_role' => $user->role,
            'deleted_at' => Carbon::now(),
            'scheduled_deletion' => Carbon::now()->addDays(30),
            'reason' => $reason,
            'ip_address' => $request->ip(),
        ]);

        // Decrement category count
        if ($item->category_id) {
            InventoryCategory::where('id', $item->category_id)->decrement('item_count');
        }

        $this->logActivity('item_deleted', 'item', $item->id, $item->name, null, ['reason' => $reason]);

        // The photo stays until the item is removed for good, so restoring
        // it from the recycle bin brings the photo back too.
        $item->delete(); // Soft delete using softDeletes trait

        return response()->json(['success' => true, 'message' => 'Item deleted successfully']);
    }

    /**
     * Why an item cannot go to the recycle bin right now, or null: units out
     * on requests or walk-ins, booked by approved requests, or still owed on
     * replacement cases.
     */
    private function deleteBlocker(InventoryItem $item): ?string
    {
        $id = (int) $item->id;
        if ((AvailabilityService::currentlyOut([$id])[$id] ?? 0) > 0) {
            return "{$item->name} is out on loan. Delete it after it comes back.";
        }
        $booked = \App\Models\BorrowRequestItem::where('item_id', $id)
            ->whereHas('borrowRequest', fn ($q) => $q->whereIn('status', ['pending_instructor', 'approved_instructor', 'ready_for_pickup']))
            ->exists();
        if ($booked) {
            return "{$item->name} is on an open request. Delete it after that request is finished or cancelled.";
        }
        if (\App\Models\ReplacementObligation::where('item_id', $id)->where('status', 'pending')->exists()) {
            return "{$item->name} still has pieces owed on a replacement case. Delete it after the case is settled.";
        }
        return null;
    }

    public function bulkDeleteItems(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'ids' => 'required|array',
            'ids.*' => 'required|integer',
            'reason' => 'nullable|string'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $ids = $request->ids;
        $reason = $request->input('reason', 'Bulk deletion');
        $user = auth()->user();

        $items = InventoryItem::whereIn('id', $ids)->get();
        $deletedCount = 0;
        $skipped = [];

        foreach ($items as $item) {
            if ($this->deleteBlocker($item)) {
                $skipped[] = $item->name;
                continue;
            }

            // Copy to deleted inventory items
            DeletedInventoryItem::create([
                'original_id' => $item->id,
                'item_data' => $item->toArray(),
                'deleted_by' => $user->id,
                'deleted_by_name' => $user->first_name . ' ' . $user->last_name,
                'deleted_by_role' => $user->role,
                'deleted_at' => Carbon::now(),
                'scheduled_deletion' => Carbon::now()->addDays(30),
                'reason' => $reason,
                'ip_address' => $request->ip(),
            ]);

            // Decrement category count
            if ($item->category_id) {
                InventoryCategory::where('id', $item->category_id)->decrement('item_count');
            }

            // Log activity
            $this->logActivity('item_deleted', 'item', $item->id, $item->name, null, ['reason' => $reason]);

            // Soft delete (the photo stays until it is removed for good)
            $item->delete();
            $deletedCount++;
        }

        return response()->json([
            'success' => true,
            'message' => "Successfully deleted {$deletedCount} items"
                . ($skipped ? '. Kept ' . count($skipped) . ' still out or booked: ' . implode(', ', array_slice($skipped, 0, 5)) : ''),
            'deleted' => $deletedCount,
            'skipped' => $skipped,
        ]);
    }

    public function bulkCreateItems(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'items' => 'required|array',
            'items.*.name' => 'required|string|max:255',
            'items.*.category' => 'required|string',
            'items.*.categoryId' => 'nullable|integer|exists:inventory_categories,id',
            'items.*.specification' => 'nullable|string',
            'items.*.toolsOrEquipment' => 'nullable|string',
            'items.*.picture' => StorageService::imageUrlRules(),
            'items.*.quantity' => 'required|integer|min:0',
            'items.*.donations' => 'nullable|integer|min:0',
            'items.*.eomCount' => 'nullable|integer|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        $createdCount = 0;
        $failedCount = 0;
        $failures = [];

        foreach ($request->items as $index => $itemData) {
            try {
                $qty = (int) ($itemData['quantity'] ?? 0);
                $donated = (int) ($itemData['donations'] ?? 0);

                $item = InventoryItem::create([
                    'name' => $itemData['name'],
                    'category' => $itemData['category'],
                    'category_id' => $itemData['categoryId'] ?? null,
                    'specification' => $itemData['specification'] ?? '',
                    'tools_or_equipment' => $itemData['toolsOrEquipment'] ?? '',
                    'picture' => $itemData['picture'] ?? null,
                    'quantity' => $qty,
                    'donations' => $donated,
                    'eom_count' => (int) ($itemData['eomCount'] ?? $qty),
                    'created_by' => $user->id,
                ]);

                if ($item->category_id) {
                    InventoryCategory::where('id', $item->category_id)->increment('item_count');
                }

                $this->logActivity('item_created', 'item', $item->id, $item->name, null, ['bulk' => true]);
                StockLedger::opening($item, 'import', ['reason' => 'Imported starting count']);
                $createdCount++;
            } catch (\Exception $e) {
                $failedCount++;
                $failures[] = [
                    'index' => $index,
                    'name' => $itemData['name'] ?? 'Unknown',
                    'error' => $e->getMessage()
                ];
            }
        }

        return response()->json([
            'createdCount' => $createdCount,
            'failedCount' => $failedCount,
            'failures' => $failures
        ], 200);
    }

    // ==========================================
    // REQUIRED ITEMS
    // ==========================================

    public function getRequiredItems()
    {
        $items = InventoryItem::where('is_required', true)->where('archived', false)->get();
        return response()->json([
            'items' => $this->transformItems($items),
            'total' => $items->count(),
            'meta' => [
                'cached' => false,
                'timestamp' => Carbon::now()->toIso8601String()
            ]
        ]);
    }

    public function bulkUpdateRequired(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'itemIds' => 'required|array',
            'itemIds.*' => 'required|integer',
            'isrequired' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $itemIds = $request->itemIds;
        $isRequired = $request->isrequired;

        InventoryItem::whereIn('id', $itemIds)->update(['is_required' => $isRequired]);

        $updatedItems = InventoryItem::whereIn('id', $itemIds)->get();

        foreach ($updatedItems as $item) {
            $this->logActivity('item_updated', 'item', $item->id, $item->name, [
                [
                    'field' => 'isrequired',
                    'oldValue' => !$isRequired,
                    'newValue' => $isRequired
                ]
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Bulk required status updated successfully',
            'items' => $this->transformItems($updatedItems),
            'updatedCount' => $updatedItems->count()
        ]);
    }

    // ==========================================
    // DELETED / RESTORE / ARCHIVED ITEMS
    // ==========================================

    public function getArchivedItems(Request $request)
    {
        $query = InventoryItem::where('archived', true);

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->whereRaw('LOWER(name) LIKE ?', [$like]);
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        $total = $query->count();
        $limit = max(1, $request->integer('limit', 10));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $items = $query->skip(($page - 1) * $limit)->take($limit)->get();

        return response()->json([
            'items' => $this->transformItems($items),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages
        ]);
    }

    public function restoreArchivedItem(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'itemId' => 'required|integer'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $item = InventoryItem::find($request->itemId);
        if (!$item) {
            return response()->json(['error' => 'Item not found'], 404);
        }

        $item->archived = false;
        $item->save();

        $this->logActivity('item_restored', 'item', $item->id, $item->name, [
            [
                'field' => 'archived',
                'oldValue' => true,
                'newValue' => false
            ]
        ]);

        return response()->json(['success' => true, 'message' => 'Item restored successfully']);
    }

    public function getDeletedItems(Request $request)
    {
        // Get deleted items
        $deletedItems = DeletedInventoryItem::query();
        $deletedCategories = DeletedInventoryCategory::query();

        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';
            $deletedItems->where('item_data->name', 'like', $search);
            $deletedCategories->where('category_data->name', 'like', $search);
        }

        $itemsData = $deletedItems->get()->map(fn($d) => [
            'id' => (string) $d->id,
            'originalId' => (string) $d->original_id,
            'type' => 'item',
            'itemData' => $d->item_data,
            'deletedBy' => (string) $d->deleted_by,
            'deletedByName' => $d->deleted_by_name,
            'deletedByRole' => $d->deleted_by_role,
            'deletedAt' => $d->deleted_at->toIso8601String(),
            'scheduledDeletion' => $d->scheduled_deletion->toIso8601String(),
            'daysRemaining' => max(0, (int) ceil(Carbon::now()->diffInDays($d->scheduled_deletion, false))),
            'reason' => $d->reason
        ]);

        $categoriesData = $deletedCategories->get()->map(fn($d) => [
            'id' => (string) $d->id,
            'originalId' => (string) $d->original_id,
            'type' => 'category',
            'categoryData' => $d->category_data,
            'deletedBy' => (string) $d->deleted_by,
            'deletedByName' => $d->deleted_by_name,
            'deletedByRole' => $d->deleted_by_role,
            'deletedAt' => $d->deleted_at->toIso8601String(),
            'scheduledDeletion' => $d->scheduled_deletion->toIso8601String(),
            'daysRemaining' => max(0, (int) ceil(Carbon::now()->diffInDays($d->scheduled_deletion, false))),
            'reason' => $d->reason
        ]);

        $combined = $itemsData->concat($categoriesData)->sortByDesc('deletedAt')->values();

        $total = $combined->count();
        $limit = max(1, $request->integer('limit', 10));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $paged = $combined->slice(($page - 1) * $limit, $limit)->values();

        return response()->json([
            'items' => $paged,
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages
        ]);
    }

    /**
     * The category a restored item belongs under: a live category with its
     * old id or name, or its deleted category brought back from the bin.
     */
    private function categoryForRestoredItem(InventoryItem $item, array $itemData): ?InventoryCategory
    {
        $oldId = (int) ($itemData['category_id'] ?? 0);
        $live = ($oldId ? InventoryCategory::find($oldId) : null)
            ?? ($item->category ? InventoryCategory::where('name', $item->category)->first() : null);
        if ($live) return $live;

        $doc = $oldId ? DeletedInventoryCategory::where('original_id', $oldId)->latest('id')->first() : null;
        if (!$doc) return null;

        $data = $doc->category_data;
        unset($data['id'], $data['deleted_at']);
        $category = InventoryCategory::create($data);
        $this->logActivity('category_restored', 'category', $category->id, $category->name, null, ['reason' => 'Restored with ' . $item->name]);
        // Its other items still in the bin follow it when they are restored.
        DeletedInventoryItem::where('reason', 'like', 'Parent category deleted:%')->get()
            ->filter(fn ($d) => (int) ($d->item_data['category_id'] ?? 0) === $oldId)
            ->each(function ($d) use ($category) {
                $data = $d->item_data;
                $data['category_id'] = $category->id;
                $d->item_data = $data;
                $d->save();
            });
        $doc->delete();
        return $category;
    }

    public function restoreDeletedItem(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'deletedId' => 'required',
            'type' => 'required|string|in:item,category'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $id = $request->deletedId;
        $type = $request->type;

        if ($type === 'item') {
            $deletedDoc = DeletedInventoryItem::find($id);
            if (!$deletedDoc) {
                return response()->json(['error' => 'Deleted record not found'], 404);
            }

            // Restore from soft delete
            $restored = InventoryItem::withTrashed()->find($deletedDoc->original_id);
            if ($restored) {
                $restored->restore();
            } else {
                // Recreate if not existing in soft deletes
                $data = $deletedDoc->item_data;
                unset($data['id']);
                unset($data['deleted_at']);
                $restored = InventoryItem::create($data);
            }

            // An item whose category was deleted comes back under it: the
            // category is brought back from the recycle bin when needed.
            if (!$restored->category_id || !InventoryCategory::whereKey($restored->category_id)->exists()) {
                $category = $this->categoryForRestoredItem($restored, $deletedDoc->item_data ?? []);
                if ($category) {
                    $restored->category_id = $category->id;
                    $restored->category = $category->name;
                    $restored->save();
                }
            }

            // Category counts (recounted: a category brought back above starts
            // from its old count)
            if ($restored->category_id) {
                InventoryCategory::where('id', $restored->category_id)
                    ->update(['item_count' => InventoryItem::where('category_id', $restored->category_id)->count()]);
            }

            $this->logActivity('item_restored', 'item', $restored->id, $restored->name);
            $deletedDoc->delete();

            return response()->json(['success' => true, 'message' => 'Item restored successfully']);
        } else {
            $deletedDoc = DeletedInventoryCategory::find($id);
            if (!$deletedDoc) {
                return response()->json(['error' => 'Deleted record not found'], 404);
            }

            $restored = InventoryCategory::find($deletedDoc->original_id);
            if (!$restored) {
                $data = $deletedDoc->category_data;
                unset($data['id']);
                $restored = InventoryCategory::create($data);
            }

            $this->logActivity('category_restored', 'category', $restored->id, $restored->name);

            // Bring back the items that were deleted together with the category.
            $restoredItems = 0;
            $children = DeletedInventoryItem::where('reason', 'like', 'Parent category deleted:%')->get()
                ->filter(fn ($doc) => (int) ($doc->item_data['category_id'] ?? 0) === (int) $deletedDoc->original_id);
            foreach ($children as $doc) {
                $item = InventoryItem::withTrashed()->find($doc->original_id);
                if ($item) {
                    $item->restore();
                } else {
                    $data = $doc->item_data;
                    unset($data['id'], $data['deleted_at']);
                    $item = InventoryItem::create($data);
                }
                $item->category_id = $restored->id;
                $item->category = $restored->name;
                $item->save();
                $this->logActivity('item_restored', 'item', $item->id, $item->name, null, ['reason' => 'Category restored']);
                $doc->delete();
                $restoredItems++;
            }
            // Items restored on their own earlier, still named after it, join it again.
            InventoryItem::whereNull('category_id')->where('category', $restored->name)
                ->update(['category_id' => $restored->id]);
            $restored->item_count = InventoryItem::where('category_id', $restored->id)->count();
            $restored->save();

            $deletedDoc->delete();

            return response()->json([
                'success' => true,
                'restoredItems' => $restoredItems,
                'message' => $restoredItems
                    ? "Category and its {$restoredItems} " . ($restoredItems === 1 ? 'item' : 'items') . ' restored'
                    : 'Category restored successfully',
            ]);
        }
    }

    public function permanentlyDelete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'deletedId' => 'required',
            'type' => 'required|string|in:item,category'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $id = $request->deletedId;
        $type = $request->type;

        if ($type === 'item') {
            $deletedDoc = DeletedInventoryItem::find($id);
            if (!$deletedDoc) {
                return response()->json(['error' => 'Deleted record not found'], 404);
            }

            $item = InventoryItem::withTrashed()->find($deletedDoc->original_id);
            // An item with borrowing history stays as a hidden record so past
            // requests, walk-ins and reports keep it (see InventoryPurge).
            $kept = $item && \App\Services\InventoryPurge::hasHistory((int) $item->id);
            if ($item && $item->trashed()) {
                \App\Services\InventoryPurge::removeForGood($item);
            }

            $deletedDoc->delete();
            return response()->json([
                'success' => true,
                'message' => $kept ? 'Removed from the recycle bin. Its borrowing history is kept in past records.' : 'Item permanently deleted',
            ]);
        } else {
            $deletedDoc = DeletedInventoryCategory::find($id);
            if (!$deletedDoc) {
                return response()->json(['error' => 'Deleted record not found'], 404);
            }

            $category = InventoryCategory::find($deletedDoc->original_id);
            if ($category) {
                $category->delete();
            }

            $deletedDoc->delete();
            return response()->json(['success' => true, 'message' => 'Category permanently deleted']);
        }
    }

    // ==========================================
    // IMAGE UPLOAD
    // ==========================================

    public function uploadImage(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'file' => 'required|image|max:10240', // Max 10MB
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $file = $request->file('file');
        
        try {
            $result = StorageService::upload($file, 'inventory');
            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Upload failed',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    // ==========================================
    // AUDIT LOGS
    // ==========================================

    public function getActivityLogs(Request $request)
    {
        $query = InventoryActivityLog::query();

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('entityType')) {
            $query->where('entity_type', $request->entityType);
        }

        if ($request->filled('entityId')) {
            $query->where('entity_id', $request->entityId);
        }

        if ($request->filled('userId')) {
            $query->where('user_id', $request->userId);
        }

        if ($start = self::queryDate($request, 'startDate')) {
            $query->where('timestamp', '>=', $start);
        }

        if ($end = self::queryDate($request, 'endDate')) {
            $query->where('timestamp', '<=', $end);
        }

        $total = $query->count();
        $limit = max(1, $request->integer('limit', 15));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $logs = $query->orderBy('timestamp', 'desc')
                      ->skip(($page - 1) * $limit)
                      ->take($limit)
                      ->get();

        return response()->json([
            'activityLogs' => (function ($rows) {
                return \App\Services\InstructorPrivacy::applies(auth()->user())
                    ? \App\Services\InstructorPrivacy::activityLogs($rows, auth()->user())
                    : $rows;
            })($logs->map(fn($h) => [
                'id' => (string) $h->id,
                'action' => $h->action,
                'entityType' => $h->entity_type,
                'entityId' => (string) $h->entity_id,
                'entityName' => $h->entity_name,
                'userId' => (string) $h->user_id,
                'userName' => $h->user_name,
                'userRole' => $h->user_role,
                'changes' => $h->changes,
                'metadata' => $h->metadata,
                'ipAddress' => $h->ip_address,
                'timestamp' => $h->timestamp->toIso8601String()
            ])->all()),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages
        ]);
    }

    // ==========================================
    // SSE STREAM
    // ==========================================

    public function stream()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'inventory_change' => [ChangeSignatures::class, 'inventory'],
        ], auth()->user());
    }

    // ==========================================
    // EXCEL EXPORTS (CSV generator that Excel opens cleanly)
    // ==========================================

    public function export(Request $request)
    {
        $sheets = explode(',', $request->input('sheets', 'inventory'));
        $columns = explode(',', $request->input('columns', 'id,name,quantity,category'));
        
        $categoriesFilter = $request->filled('categories') ? explode(',', $request->categories) : [];
        $specificationsFilter = $request->filled('specifications') ? explode(',', $request->specifications) : [];
        $toolsFilter = $request->filled('tools') ? explode(',', $request->tools) : [];

        $query = InventoryItem::where('archived', false);
        if (!empty($categoriesFilter)) {
            $query->whereIn('category', $categoriesFilter);
        }

        $items = $query->get();

        // Create CSV output
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="inventory-export.csv"',
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0'
        ];

        $callback = function() use ($items, $columns) {
            $file = fopen('php://output', 'w');

            // Explicit human-readable labels – must match the import parser's known headers
            $columnLabels = [
                'id'                    => 'ID',
                'name'                  => 'Name',
                'category'              => 'Category',
                'specification'         => 'Specification',
                'toolsOrEquipment'      => 'Tools or Equipment',
                'quantity'              => 'Current Count',
                'donations'             => 'Donations',
                'eomCount'              => 'EOM Count',
                'unitPrice'             => 'Unit Price',
                'isrequired'            => 'Required',
                'maxQuantityPerRequest' => 'Max Quantity Per Request',
                'image'                 => 'Picture',
                'picture'               => 'Picture',
            ];
            $headerTitles = array_map(fn($col) => $columnLabels[$col] ?? ucfirst(preg_replace('/(?<!^)[A-Z]/', ' $0', $col)), $columns);
            // Spreadsheet apps run a cell starting with = + - @ (or tab/CR) as a formula; a leading quote keeps it text.
            $safe = fn ($v) => is_string($v) && $v !== '' && !is_numeric($v) && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true)
                ? "'" . $v
                : $v;
            fputcsv($file, array_map($safe, $headerTitles));

            foreach ($items as $item) {
                $row = [];
                foreach ($columns as $column) {
                    switch ($column) {
                        case 'id': $row[] = $item->id; break;
                        case 'name': $row[] = $item->name; break;
                        case 'category': $row[] = $item->category; break;
                        case 'specification': $row[] = $item->specification; break;
                        case 'toolsOrEquipment': $row[] = $item->tools_or_equipment; break;
                        case 'quantity': $row[] = $item->quantity; break;
                        case 'donations': $row[] = $item->donations; break;
                        case 'eomCount': $row[] = $item->eom_count; break;
                        case 'unitPrice': $row[] = $item->unit_price; break;
                        case 'isrequired': $row[] = $item->is_required ? 'Yes' : 'No'; break;
                        case 'maxQuantityPerRequest': $row[] = $item->max_quantity_per_request; break;
                        case 'image':
                        case 'picture': $row[] = $item->picture ?? ''; break;
                        default: $row[] = '';
                    }
                }
                fputcsv($file, array_map($safe, $row));
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    public function getAllBorrowers(Request $request)
    {
        // Instructors see only their own classes, the same rule as the requests list.
        $user = $request->user();
        $ownClassIds = $user && $user->role === 'instructor'
            ? DB::table('class_code_instructor')->where('user_id', $user->id)->pluck('class_code_id')
            : null;

        $borrowRequestItems = \App\Models\BorrowRequestItem::whereHas('borrowRequest', function($q) use ($user, $ownClassIds) {
                $q->whereIn('status', ['borrowed', 'pending_return', 'pending_appeal']);
                if ($ownClassIds !== null) {
                    $q->where(fn ($own) => $own->where('instructor_id', $user->id)->orWhereIn('class_code_id', $ownClassIds));
                }
            })
            ->with(['borrowRequest.student', 'borrowRequest.instructor', 'borrowRequest.classCode', 'item'])
            ->get();
            
        $borrowers = $borrowRequestItems->map(function($bri) {
            $br = $bri->borrowRequest;
            return [
                'borrow_request_id' => $br->id,
                'item_id' => $bri->item_id,
                'item_name' => $bri->name ?? ($bri->item ? $bri->item->name : 'Unknown Item'),
                'item_specification' => $bri->item ? $bri->item->specification : '',
                'item_category' => $bri->category ?? ($bri->item ? $bri->item->category : ''),
                'item_picture' => $bri->picture ?? ($bri->item ? $bri->item->picture : null),
                'quantity' => $bri->quantity,
                'due_date' => $bri->due_date ? $bri->due_date->toIso8601String() : ($br->return_date ? $br->return_date->toIso8601String() : null),
                'borrow_date' => $br->borrow_date ? $br->borrow_date->toIso8601String() : null,
                'status' => $br->status,
                'student' => $br->student ? [
                    'id' => $br->student->id,
                    'name' => trim($br->student->first_name . ' ' . $br->student->last_name),
                    'email' => $br->student->email,
                ] : null,
                'instructor' => $br->instructor ? [
                    'id' => $br->instructor->id,
                    'name' => trim($br->instructor->first_name . ' ' . $br->instructor->last_name),
                    'email' => $br->instructor->email,
                ] : null,
                'class_code' => $br->classCode ? [
                    'id' => $br->classCode->id,
                    'code' => $br->classCode->code,
                    'name' => $br->classCode->name,
                ] : null,
            ];
        });

        // Walk-ins (lent over the counter) hold units too; instructors see only their classes' walk-ins.
        $walkIns = \App\Models\WalkInTransactionItem::whereNotNull('item_id')
            ->whereIn('walk_in_transaction_id', \App\Http\Controllers\WalkInTransactionController::scopeForViewer(
                \App\Models\WalkInTransaction::where('status', 'borrowed'), $user)->select('id'))
            ->get();
        $walkInHeaders = \App\Models\WalkInTransaction::whereIn('id', $walkIns->pluck('walk_in_transaction_id')->unique())->get()->keyBy('id');
        $items = InventoryItem::withTrashed()->whereIn('id', $walkIns->pluck('item_id')->unique())->get()->keyBy('id');

        foreach ($walkIns as $line) {
            $w = $walkInHeaders[$line->walk_in_transaction_id] ?? null;
            if (!$w) {
                continue;
            }
            $item = $items[$line->item_id] ?? null;
            $borrowers->push([
                'borrow_request_id' => null,
                'source' => 'walk_in',
                'reference' => $w->reference,
                'item_id' => $line->item_id,
                'item_name' => $line->name ?? $item?->name ?? 'Unknown Item',
                'item_specification' => $item?->specification ?? '',
                'item_category' => $line->category ?? $item?->category ?? '',
                'item_picture' => $item?->picture,
                'quantity' => (int) $line->quantity,
                'due_date' => $w->return_date ? Carbon::parse($w->return_date)->toIso8601String() : null,
                'borrow_date' => $w->borrow_date ? Carbon::parse($w->borrow_date)->toIso8601String() : null,
                'status' => 'walk_in',
                'student' => [
                    'id' => $w->student_id,
                    'name' => $w->student_name,
                    'email' => $w->email,
                ],
                'instructor' => null,
                'class_code' => $w->class_code ? ['id' => null, 'code' => $w->class_code, 'name' => null] : null,
            ]);
        }

        return response()->json([
            'borrowers' => $borrowers->values()
        ]);
    }
}

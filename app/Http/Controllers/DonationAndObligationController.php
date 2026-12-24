<?php

namespace App\Http\Controllers;

use App\Services\StockLedger;
use Illuminate\Http\Request;
use App\Models\Donation;
use App\Models\DonationDeed;
use Illuminate\Support\Facades\Schema;
use App\Models\ReplacementObligation;
use App\Models\InventoryItem;
use App\Models\InventoryCategory;
use App\Models\BorrowRequest;
use App\Models\BorrowRequestEvent;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Carbon\Carbon;
use DB;
use App\Services\ChangeSignatures;
use App\Services\InventoryVariance;
use App\Services\StreamService;
use App\Services\ReplacementCases;

class DonationAndObligationController extends Controller
{
    // ==========================================
    // DONATIONS TRANSFORMATION & CRUD
    // ==========================================

    /**
     * @param \App\Models\Donation|\stdClass $donation
     * @return array
     */
    private function transformDonation($donation)
    {
        return [
            'id' => (string) $donation->id,
            'receiptNumber' => $donation->receipt_number,
            'donorName' => $donation->donor_name,
            'itemName' => $donation->item_name,
            'quantity' => (int) $donation->quantity,
            'unit' => $donation->unit,
            'purpose' => $donation->purpose,
            'date' => $donation->date ? $donation->date->toIso8601String() : null,
            'notes' => $donation->notes,
            'inventoryAction' => $donation->inventory_action,
            'inventoryItemId' => $donation->inventory_item_id ? (string) $donation->inventory_item_id : null,
            // Photo of the donated inventory item.
            'picture' => $donation->item?->picture,
            // Staff member who logged the donation (shown in the details window).
            'recordedBy' => $donation->creator ? trim($donation->creator->first_name . ' ' . $donation->creator->last_name) : null,
            // Declared value: the cost of one unit, and of the whole donation.
            'unitCost' => $donation->unit_cost !== null ? (float) $donation->unit_cost : null,
            'totalValue' => $donation->unit_cost !== null ? round((float) $donation->unit_cost * (int) $donation->quantity, 2) : null,
            // Deed of donation: pending until the signed copy is uploaded.
            'deedStatus' => $donation->deed_status ?? 'pending',
            'deedFileUrl' => $donation->deed_file_url,
            'deedSignedAt' => $donation->deed_signed_at ? $donation->deed_signed_at->toIso8601String() : null,
            // The deed this line was given under, shared by every item on it.
            'deed' => $donation->deed ? $this->transformDeed($donation->deed) : null,
            // A receipt-only line records an amount and adds nothing to stock.
            'receiptOnly' => (bool) ($donation->deed?->or_number && !$donation->inventory_item_id),
            'createdAt' => $donation->created_at->toIso8601String(),
            'updatedAt' => $donation->updated_at->toIso8601String(),
        ];
    }

    private function transformDeed(DonationDeed $deed): array
    {
        return [
            'id' => (string) $deed->id,
            'reference' => $deed->reference,
            'representativeName' => $deed->representative_name,
            'submitterEmail' => $deed->submitter_email,
            'studentId' => $deed->student_id ? (string) $deed->student_id : null,
            'program' => $deed->program,
            'dateDonated' => $deed->date_donated?->toDateString(),
            'orNumber' => $deed->or_number,
            'declaredTotal' => $deed->declared_total !== null ? (float) $deed->declared_total : null,
            'notes' => $deed->notes,
            'files' => array_values($deed->files ?? []),
        ];
    }

    public function getDonations(Request $request)
    {
        // Donor names and values are for staff only.
        if (auth()->user()?->role === 'student') {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $query = Donation::query()->with(['item', 'creator', 'deed']);

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw('LOWER(receipt_number) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(donor_name) LIKE ?', [$like])
                  ->orWhereRaw('LOWER(item_name) LIKE ?', [$like])
                  ->orWhereHas('deed', function ($deed) use ($like) {
                      $deed->whereRaw('LOWER(reference) LIKE ?', [$like])
                           ->orWhereRaw('LOWER(or_number) LIKE ?', [$like]);
                  });
            });
        }

        $total = $query->count();
        $limit = max(1, $request->integer('limit', 50));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $donations = $query->orderBy('created_at', 'desc')
                           ->skip(($page - 1) * $limit)
                           ->take($limit)
                           ->get();

        return response()->json([
            'donations' => $donations->map(fn($d) => $this->transformDonation($d)),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages
        ]);
    }

    public function getDonationById($id)
    {
        if (auth()->user()?->role === 'student') {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        $donation = Donation::find($id);
        if (!$donation) {
            return response()->json(['error' => 'Donation record not found'], 404);
        }
        return response()->json([
            'donation' => $this->transformDonation($donation)
        ]);
    }

    public function createDonation(Request $request)
    {
        if ($denied = $this->denyUnlessManager()) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'inventoryAction' => 'required|in:new_item,add_to_existing',
            'donorName' => 'required|string|max:255',
            'quantity' => 'required|integer|min:1',
            'unit' => 'nullable|string|max:50',
            'purpose' => 'required|string',
            'date' => 'required|date',
            'notes' => 'nullable|string',
            'unitCost' => 'nullable|numeric|min:0|max:9999999999',
            
            // Required if new_item
            'itemName' => 'required_if:inventoryAction,new_item|string|max:255',
            'category' => 'required_if:inventoryAction,new_item|string',
            'categoryId' => 'nullable|integer|exists:inventory_categories,id',
            'specification' => 'nullable|string',
            'toolsOrEquipment' => 'nullable|string',
            'picture' => 'nullable|string',
            
            // Required if add_to_existing
            'inventoryItemId' => 'required_if:inventoryAction,add_to_existing|integer|exists:inventory_items,id'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        $receiptNumber = 'DON-' . date('Ymd') . '-' . mt_rand(1000, 9999);

        // Ensure receipt number is unique
        while (Donation::where('receipt_number', $receiptNumber)->exists()) {
            $receiptNumber = 'DON-' . date('Ymd') . '-' . mt_rand(1000, 9999);
        }

        $inventoryItemId = null;
        $itemName = $request->itemName;

        if ($request->inventoryAction === 'new_item') {
            // Create a new inventory item representing the donation
            $invItem = InventoryItem::create([
                'name' => $request->itemName,
                'category' => $request->category,
                'category_id' => $request->categoryId,
                'specification' => $request->specification,
                'tools_or_equipment' => $request->toolsOrEquipment ?? '',
                'picture' => $request->picture ?? null,
                'quantity' => 0,
                'unit_price' => $request->unitCost,
                'donations' => $request->quantity,
                // Donated stock is new this month, so it does not raise the
                // starting count: it shows as Over until the month is closed.
                'eom_count' => InventoryVariance::available() ? 0 : $request->quantity,
                'created_by' => $user->id,
            ]);

            // Increment category count
            if ($invItem->category_id) {
                InventoryCategory::where('id', $invItem->category_id)->increment('item_count');
            }
            StockLedger::opening($invItem, 'donation', [
                'reason' => 'Donated by ' . $request->donorName,
                'sourceType' => 'donation',
                'sourceLabel' => $receiptNumber,
            ]);

            $inventoryItemId = $invItem->id;
        } else {
            // Add quantity to existing inventory item
            $invItem = InventoryItem::find($request->inventoryItemId);
            StockLedger::move($invItem->id, (int) $request->quantity, 'donation', [
                'bucket' => 'donations',
                'reason' => 'Donated by ' . $request->donorName,
                'sourceType' => 'donation',
                'sourceLabel' => $receiptNumber,
            ]);
            $invItem->refresh();
            if (!InventoryVariance::available()) {
                $invItem->eom_count += $request->quantity;
                $invItem->save();
            }

            $inventoryItemId = $invItem->id;
            $itemName = $invItem->name;
        }

        $donation = Donation::create([
            'receipt_number' => $receiptNumber,
            'donor_name' => $request->donorName,
            'item_name' => $itemName,
            'quantity' => $request->quantity,
            'unit' => $request->unit,
            'purpose' => $request->purpose,
            'date' => Carbon::parse($request->date),
            'notes' => $request->notes,
            'inventory_action' => $request->inventoryAction,
            'inventory_item_id' => $inventoryItemId,
            'created_by' => $user->id,
        ] + (self::tracksDonationValue() ? ['unit_cost' => $request->unitCost] : []));

        return response()->json($this->transformDonation($donation), 201);
    }

    public function addDonationQuantity(Request $request, $id)
    {
        if ($denied = $this->denyUnlessManager()) {
            return $denied;
        }

        $donation = Donation::find($id);
        if (!$donation) {
            return response()->json(['error' => 'Donation record not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'quantityToAdd' => 'required|integer|min:1',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid quantity', 'details' => $validator->errors()], 400);
        }

        $qtyToAdd = $request->quantityToAdd;

        // Increment donation
        $donation->increment('quantity', $qtyToAdd);
        if ($request->filled('notes')) {
            $donation->notes = ($donation->notes ? $donation->notes . "\n" : "") . "Added: " . $request->notes;
            $donation->save();
        }

        // Increment inventory item donations
        if ($donation->inventory_item_id) {
            $invItem = InventoryItem::find($donation->inventory_item_id);
            if ($invItem) {
                StockLedger::move($invItem->id, (int) $qtyToAdd, 'donation', [
                    'bucket' => 'donations',
                    'reason' => 'More units donated by ' . $donation->donor_name,
                    'sourceType' => 'donation',
                    'sourceId' => $donation->id,
                    'sourceLabel' => $donation->receipt_number,
                ]);
                $invItem->refresh();
                if (!InventoryVariance::available()) {
                    $invItem->eom_count += $qtyToAdd;
                    $invItem->save();
                }
            }
        }

        return response()->json($this->transformDonation($donation));
    }

    public function updateDonation(Request $request, $id)
    {
        if ($denied = $this->denyUnlessManager()) {
            return $denied;
        }

        $donation = Donation::find($id);
        if (!$donation) {
            return response()->json(['error' => 'Donation record not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'donorName' => 'sometimes|required|string|max:255',
            'purpose' => 'sometimes|required|string',
            'date' => 'sometimes|required|date',
            'notes' => 'nullable|string',
            'quantity' => 'sometimes|required|integer|min:1',
            'unitCost' => 'nullable|numeric|min:0|max:9999999999'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $oldQty = $donation->quantity;

        $updateData = [];
        if ($request->has('donorName')) $updateData['donor_name'] = $request->donorName;
        if ($request->has('purpose')) $updateData['purpose'] = $request->purpose;
        if ($request->has('date')) $updateData['date'] = Carbon::parse($request->date);
        if ($request->has('notes')) $updateData['notes'] = $request->notes;
        if ($request->has('quantity')) $updateData['quantity'] = $request->quantity;
        if ($request->has('unitCost') && self::tracksDonationValue()) $updateData['unit_cost'] = $request->unitCost;

        $donation->update($updateData);

        // Re-adjust stock if quantity changed
        if ($request->has('quantity') && $oldQty != $request->quantity) {
            $diff = $request->quantity - $oldQty;
            if ($donation->inventory_item_id) {
                $invItem = InventoryItem::find($donation->inventory_item_id);
                if ($invItem) {
                    StockLedger::move($invItem->id, (int) $diff, 'donation_edit', [
                        'bucket' => 'donations',
                        'reason' => "Donation corrected from {$oldQty} to {$request->quantity}",
                        'sourceType' => 'donation',
                        'sourceId' => $donation->id,
                        'sourceLabel' => $donation->receipt_number,
                    ]);
                    $invItem->refresh();
                    if (!InventoryVariance::available()) {
                        $invItem->eom_count += $diff;
                        $invItem->save();
                    }
                }
            }
        }

        return response()->json($this->transformDonation($donation));
    }

    public function deleteDonation($id)
    {
        if ($denied = $this->denyUnlessManager()) {
            return $denied;
        }

        $donation = Donation::find($id);
        if (!$donation) {
            return response()->json(['error' => 'Donation record not found'], 404);
        }

        // Subtract quantity from inventory
        if ($donation->inventory_item_id) {
            $invItem = InventoryItem::find($donation->inventory_item_id);
            if ($invItem && min($donation->quantity, $invItem->donations) > 0) {
                StockLedger::move($invItem->id, -min((int) $donation->quantity, (int) $invItem->donations), 'donation_removed', [
                    'bucket' => 'donations',
                    'reason' => 'Donation record deleted',
                    'sourceType' => 'donation',
                    'sourceId' => $donation->id,
                    'sourceLabel' => $donation->receipt_number,
                ]);
            }
        }

        $deedId = $donation->deed_id;
        $donation->delete();

        // A deed with no lines left has nothing to describe.
        if ($deedId && !Donation::where('deed_id', $deedId)->exists()) {
            DonationDeed::where('id', $deedId)->delete();
        }

        return response()->json(['success' => true, 'message' => 'Donation deleted successfully']);
    }

    /** Roles that record, change and delete donations; instructors only view them. */
    private const DONATION_MANAGERS = ['custodian', 'superadmin', 'admin'];

    /** Recording, changing and deleting donations is for the managing roles. */
    private function denyUnlessManager()
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, self::DONATION_MANAGERS, true)) {
            return response()->json(['error' => 'You do not have permission to perform this action.'], 403);
        }
        return null;
    }

    private static ?bool $tracksDonationValue = null;

    /** False until the cost-and-deed migration has run. */
    private static function tracksDonationValue(): bool
    {
        return self::$tracksDonationValue ??= Schema::hasColumn('donations', 'unit_cost');
    }

    private function newReceiptNumber(): string
    {
        do {
            $receiptNumber = 'DON-' . date('Ymd') . '-' . mt_rand(1000, 9999);
        } while (Donation::where('receipt_number', $receiptNumber)->exists());

        return $receiptNumber;
    }

    /** DEED-<year donated>-<running number>. */
    private function newDeedReference(Carbon $dateDonated): string
    {
        $prefix = 'DEED-' . $dateDonated->format('Y') . '-';
        $last = DonationDeed::where('reference', 'like', $prefix . '%')->orderBy('reference', 'desc')->value('reference');
        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        do {
            $reference = $prefix . str_pad((string) $next++, 4, '0', STR_PAD_LEFT);
        } while (DonationDeed::where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * POST /api/donations/deeds
     *
     * Record one deed of donation: who gave it, for which program, and every
     * item on it with its quantity and value. A deed may instead carry only an
     * official receipt number and an amount, which adds nothing to stock.
     *
     * An item whose name matches an inventory item adds to it; otherwise the
     * item is created. Everything is saved together or not at all.
     */
    public function createDeed(Request $request)
    {
        if ($denied = $this->denyUnlessManager()) {
            return $denied;
        }

        $validator = Validator::make($request->all(), [
            'representativeName' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'program' => 'required|in:BSHM,BSTM',
            // Today on the lab's calendar, not the server's UTC one.
            'dateDonated' => 'required|date|before_or_equal:' . \Carbon\Carbon::today('Asia/Manila')->toDateString(),
            'orNumber' => 'nullable|string|max:50',
            'declaredTotal' => 'nullable|numeric|min:0|max:9999999999',
            'notes' => 'nullable|string|max:2000',
            'files' => 'nullable|array|max:5',
            'files.*' => 'url|max:2048',
            'items' => 'nullable|array|max:50',
            'items.*.itemName' => 'required|string|max:255',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.unitCost' => 'nullable|numeric|min:0|max:9999999999',
            'items.*.unit' => 'nullable|string|max:50',
            'items.*.category' => 'nullable|string|max:255',
            'items.*.toolsOrEquipment' => 'nullable|in:Tools,Equipment',
            'items.*.picture' => array_merge(\App\Services\StorageService::imageUrlRules(), ['max:255']),
        ], [], [
            'representativeName' => 'representative', 'dateDonated' => 'date donated',
            'orNumber' => 'OR number', 'declaredTotal' => 'total value',
            'items.*.itemName' => 'item name', 'items.*.quantity' => 'quantity', 'items.*.unitCost' => 'value',
            'items.*.picture' => 'photo',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => $validator->errors()->first(), 'details' => $validator->errors()], 400);
        }

        $items = $request->input('items') ?? [];
        $receiptOnly = count($items) === 0;
        if ($receiptOnly && (!$request->filled('orNumber') || !$request->filled('declaredTotal'))) {
            return response()->json(['error' => 'Add at least one item, or enter the OR number and the amount.'], 400);
        }

        $user = auth()->user();
        $files = array_values($request->input('files') ?? []);
        $dateDonated = Carbon::parse($request->dateDonated);
        $email = $request->filled('email') ? mb_strtolower(trim($request->email)) : null;

        $result = DB::transaction(function () use ($request, $items, $receiptOnly, $user, $files, $dateDonated, $email) {
            // A representative who is a student is linked to their record.
            $student = $email ? User::where('role', 'student')->where('email', $email)->first() : null;

            $deed = DonationDeed::create([
                'reference' => $this->newDeedReference($dateDonated),
                'representative_name' => trim($request->representativeName),
                'submitter_email' => $email,
                'student_id' => $student?->id,
                'program' => $request->program,
                'date_donated' => $dateDonated->toDateString(),
                'or_number' => $request->orNumber,
                'declared_total' => $request->declaredTotal,
                'notes' => $request->notes,
                'files' => $files,
                'submitted_at' => Carbon::now(),
                'encoded_by' => $user->id,
            ]);

            $shared = [
                'donor_name' => $deed->representative_name,
                'date' => $dateDonated,
                'notes' => $request->notes,
                'created_by' => $user->id,
                'deed_id' => $deed->id,
                'deed_status' => $files ? 'signed' : 'pending',
                'deed_file_url' => $files[0] ?? null,
                'deed_signed_at' => $files ? Carbon::now() : null,
                'deed_uploaded_by' => $files ? $user->id : null,
            ];

            if ($receiptOnly) {
                Donation::create($shared + [
                    'receipt_number' => $this->newReceiptNumber(),
                    'item_name' => 'Cash donation (OR No. ' . $request->orNumber . ')',
                    'quantity' => 1,
                    'purpose' => 'Cash donation to CHTM laboratory',
                    'inventory_action' => 'new_item',
                    'inventory_item_id' => null,
                    'unit_cost' => $request->declaredTotal,
                ]);
                return $deed;
            }

            $baselineFollows = !InventoryVariance::available();

            foreach ($items as $row) {
                $name = trim($row['itemName']);
                $quantity = (int) $row['quantity'];
                $unitCost = isset($row['unitCost']) && $row['unitCost'] !== '' ? (float) $row['unitCost'] : null;

                $item = InventoryItem::where('archived', false)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->orderBy('id')
                    ->first();

                if ($item) {
                    StockLedger::move($item->id, $quantity, 'donation', [
                        'bucket' => 'donations',
                        'reason' => 'Donation received',
                        'sourceType' => 'donation',
                    ]);
                    // A photo is only added where there is none; it never replaces one.
                    if (!$item->picture && !empty($row['picture'])) {
                        InventoryItem::whereKey($item->id)->update(['picture' => $row['picture']]);
                    }
                    if ($baselineFollows) {
                        $item->increment('eom_count', $quantity);
                    }
                    $action = 'add_to_existing';
                } else {
                    // An item's category is its type: Tools or Equipment.
                    $type = $row['toolsOrEquipment'] ?? 'Tools';
                    $categoryName = trim((string) ($row['category'] ?? '')) ?: $type;
                    $category = InventoryCategory::whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])->first()
                        ?? InventoryCategory::create(['name' => $categoryName, 'created_by' => $user->id]);

                    $item = InventoryItem::create([
                        'name' => $name,
                        'category' => $category->name,
                        'category_id' => $category->id,
                        'tools_or_equipment' => $type,
                        'picture' => $row['picture'] ?? null,
                        'quantity' => 0,
                        'unit_price' => $unitCost,
                        'donations' => $quantity,
                        // New this month, so it shows as Over until the month is closed.
                        'eom_count' => $baselineFollows ? $quantity : 0,
                        'created_by' => $user->id,
                    ]);
                    $category->increment('item_count');
                    StockLedger::opening($item, 'donation', ['reason' => 'Donation received (new item)', 'sourceType' => 'donation']);
                    $action = 'new_item';
                }

                Donation::create($shared + [
                    'receipt_number' => $this->newReceiptNumber(),
                    'item_name' => $item->name,
                    'quantity' => $quantity,
                    'unit' => $row['unit'] ?? null,
                    'purpose' => 'Item donation to CHTM laboratory',
                    'inventory_action' => $action,
                    'inventory_item_id' => $item->id,
                    'unit_cost' => $unitCost,
                ]);
            }

            return $deed;
        });

        $lines = Donation::with(['item', 'creator', 'deed'])->where('deed_id', $result->id)->orderBy('id')->get();

        return response()->json([
            'deed' => $this->transformDeed($result),
            'donations' => $lines->map(fn($d) => $this->transformDonation($d)),
        ], 201);
    }

    /**
     * POST /api/donations/{id}/deed
     *
     * Attach the signed deed of donation (PDF or image, up to 5 files). The
     * files are uploaded by the client first; this records where they are and
     * marks the deed as signed for every item given under it.
     */
    public function attachDeed(Request $request, $id)
    {
        if ($denied = $this->denyUnlessManager()) {
            return $denied;
        }
        $user = auth()->user();

        $donation = Donation::find($id);
        if (!$donation) {
            return response()->json(['error' => 'Donation record not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'fileUrl' => 'required_without:fileUrls|url|max:2048',
            'fileUrls' => 'required_without:fileUrl|array|min:1|max:5',
            'fileUrls.*' => 'url|max:2048',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Upload the signed deed first.', 'details' => $validator->errors()], 400);
        }

        $added = $request->input('fileUrls') ?? [$request->fileUrl];

        DB::transaction(function () use ($donation, $added, $user) {
            // A donation recorded before deeds existed gets one of its own.
            $deed = $donation->deed ?? DonationDeed::create([
                'reference' => $this->newDeedReference($donation->date ?? $donation->created_at),
                'representative_name' => $donation->donor_name,
                'date_donated' => ($donation->date ?? $donation->created_at)->toDateString(),
                'files' => [],
                'encoded_by' => $donation->created_by,
            ]);

            $files = array_slice(array_values(array_unique(array_merge($deed->files ?? [], $added))), 0, 5);
            $deed->update(['files' => $files]);

            $signed = [
                'deed_id' => $deed->id,
                'deed_status' => 'signed',
                'deed_file_url' => $files[0],
                'deed_signed_at' => Carbon::now(),
                'deed_uploaded_by' => $user->id,
            ];
            $donation->update($signed);
            Donation::where('deed_id', $deed->id)->where('id', '!=', $donation->id)->update($signed);
        });

        return response()->json($this->transformDonation($donation->fresh(['item', 'creator', 'deed'])));
    }

    /**
     * POST /api/donations/import
     *
     * Record many donations at once from a spreadsheet the client has already
     * parsed. Every row is checked before anything is written, and the rows
     * are saved together: a sheet with one bad row changes nothing.
     *
     * A row whose item name matches an inventory item adds to it; otherwise
     * the item is created.
     */
    public function importDonations(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, self::DONATION_MANAGERS, true)) {
            return response()->json(['error' => 'You do not have permission to perform this action.'], 403);
        }

        $rows = $request->input('rows');
        if (!is_array($rows) || count($rows) === 0) {
            return response()->json(['error' => 'The file has no donation rows.'], 400);
        }
        if (count($rows) > 500) {
            return response()->json(['error' => 'Import up to 500 donations at a time.'], 400);
        }

        $errors = [];
        foreach ($rows as $index => $row) {
            $validator = Validator::make(is_array($row) ? $row : [], [
                'donorName' => 'required|string|max:255',
                'itemName' => 'required|string|max:255',
                'quantity' => 'required|integer|min:1',
                'unitCost' => 'nullable|numeric|min:0|max:9999999999',
                'date' => 'nullable|date',
                'purpose' => 'nullable|string|max:1000',
                'notes' => 'nullable|string|max:1000',
                'category' => 'nullable|string|max:255',
                'unit' => 'nullable|string|max:50',
            ], [], [
                'donorName' => 'donor', 'itemName' => 'item', 'unitCost' => 'unit cost',
            ]);

            foreach ($validator->errors()->all() as $message) {
                // Row numbers match the spreadsheet: row 1 is the header.
                $errors[] = ['row' => $index + 2, 'message' => $message];
            }
        }

        if ($errors) {
            return response()->json([
                'error' => 'Some rows need fixing. Nothing was imported.',
                'rowErrors' => array_slice($errors, 0, 100),
            ], 422);
        }

        $summary = DB::transaction(function () use ($rows, $user) {
            $created = 0;
            $newItems = 0;
            $units = 0;
            $value = 0.0;
            $tracksValue = self::tracksDonationValue();
            $baselineFollows = !InventoryVariance::available();

            foreach ($rows as $row) {
                $name = trim($row['itemName']);
                $quantity = (int) $row['quantity'];
                $unitCost = isset($row['unitCost']) && $row['unitCost'] !== '' ? (float) $row['unitCost'] : null;

                $item = InventoryItem::where('archived', false)
                    ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                    ->first();

                if ($item) {
                    StockLedger::move($item->id, $quantity, 'donation', [
                        'bucket' => 'donations',
                        'reason' => 'Donation received',
                        'sourceType' => 'donation',
                    ]);
                    if ($baselineFollows) {
                        $item->increment('eom_count', $quantity);
                    }
                    $action = 'add_to_existing';
                } else {
                    $categoryName = trim((string) ($row['category'] ?? '')) ?: 'General';
                    $category = InventoryCategory::whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])->first();

                    $item = InventoryItem::create([
                        'name' => $name,
                        'category' => $category->name ?? $categoryName,
                        'category_id' => $category->id ?? null,
                        'tools_or_equipment' => '',
                        'quantity' => 0,
                        'unit_price' => $unitCost,
                        'donations' => $quantity,
                        'eom_count' => $baselineFollows ? $quantity : 0,
                        'created_by' => $user->id,
                    ]);
                    if ($category) {
                        $category->increment('item_count');
                    }
                    StockLedger::opening($item, 'donation', ['reason' => 'Donation received (new item)', 'sourceType' => 'donation']);
                    $action = 'new_item';
                    $newItems++;
                }

                Donation::create(array_merge([
                    'receipt_number' => $this->newReceiptNumber(),
                    'donor_name' => trim($row['donorName']),
                    'item_name' => $item->name,
                    'quantity' => $quantity,
                    'unit' => $row['unit'] ?? null,
                    'purpose' => trim((string) ($row['purpose'] ?? '')) ?: 'Donation',
                    'date' => !empty($row['date']) ? Carbon::parse($row['date']) : Carbon::now(),
                    'notes' => $row['notes'] ?? null,
                    'inventory_action' => $action,
                    'inventory_item_id' => $item->id,
                    'created_by' => $user->id,
                ], $tracksValue ? ['unit_cost' => $unitCost] : []));

                $created++;
                $units += $quantity;
                $value += ($unitCost ?? 0) * $quantity;
            }

            return ['imported' => $created, 'newItems' => $newItems, 'units' => $units, 'totalValue' => round($value, 2)];
        });

        return response()->json(array_merge(['success' => true], $summary));
    }

    public function streamDonations()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'donation_change' => [ChangeSignatures::class, 'donations'],
        ], auth()->user());
    }

    // ==========================================
    // REPLACEMENT OBLIGATIONS CRUD
    // ==========================================

    /**
     * One replacement case for the screens: who, what, the ratio, the price
     * kept from when it opened, and (when loaded) its history and class.
     *
     * @param \App\Models\ReplacementObligation $ob
     */
    private function transformObligation($ob, array $context = [])
    {
        $student = $ob->student;
        $balance = max(0, $ob->amount - $ob->amount_paid);
        $price = $ob->unit_price !== null ? (float) $ob->unit_price : null;
        $req = $context['requests'][(int) $ob->borrow_request_id] ?? null;
        $walkIn = $ob->isWalkIn() ? ($context['walkIns'][(int) $ob->walk_in_transaction_id] ?? null) : null;
        $events = $ob->relationLoaded('events') ? $ob->events : collect();
        $pings = $events->where('type', 'ping');

        return [
            'id' => (string) $ob->id,
            // A walk-in case has no request: it names the walk-in instead.
            'source' => $ob->isWalkIn() ? 'walk_in' : 'request',
            'borrowRequestId' => $ob->borrow_request_id ? (string) $ob->borrow_request_id : null,
            'walkInId' => $ob->walk_in_transaction_id ? (string) $ob->walk_in_transaction_id : null,
            'requestCode' => $ob->isWalkIn() ? ($walkIn?->reference ?? 'Walk-in') : 'REQ-' . strtoupper(substr((string) $ob->borrow_request_id, -6)),
            // Null for a walk-in guest with no account.
            'studentId' => $ob->student_id ? (string) $ob->student_id : null,
            'studentName' => $ob->borrowerName(),
            'studentEmail' => $student ? $student->email : ($walkIn?->email ?? ''),
            'studentNumber' => $student?->student_number ?? $walkIn?->student_identifier,
            'studentProfilePhotoUrl' => $student ? $student->profile_photo_url : null,
            'className' => $req?->classCode ? (trim("{$req->classCode->course_code} - {$req->classCode->section}", ' -') ?: $req->classCode->code) : ($walkIn?->class_code ?: null),
            'classTitle' => $req?->classCode?->course_name ?? null,
            'instructorName' => $req?->instructor ? trim("{$req->instructor->first_name} {$req->instructor->last_name}") : null,
            'itemId' => (string) $ob->item_id,
            'itemName' => $ob->item_name,
            'itemCategory' => $ob->item_category,
            'itemPicture' => $context['pictures'][(int) $ob->item_id] ?? null,
            'itemSpecification' => $context['specs'][(int) $ob->item_id] ?? null,
            'quantity' => (int) $ob->quantity,
            'ratio' => (int) ($ob->ratio ?? 1),
            'unitPrice' => $price,
            'totalValue' => $price !== null ? round($price * (int) $ob->amount, 2) : null,
            'type' => $ob->type,
            'status' => $ob->status,
            'amount' => (int) $ob->amount,
            'amountPaid' => (int) $ob->amount_paid,
            'surplusQuantity' => (int) ($ob->surplus_quantity ?? 0),
            'balance' => $balance,
            'pingCount' => $pings->count(),
            'lastPingAt' => $pings->first()?->created_at?->toIso8601String(),
            'resolutionType' => $ob->resolution_type,
            'resolutionDate' => $ob->resolution_date ? $ob->resolution_date->toIso8601String() : null,
            'resolutionNotes' => $ob->resolution_notes,
            'paymentReference' => $ob->payment_reference,
            'incidentDate' => $ob->incident_date->toIso8601String(),
            // Only what the custodian wrote; the names, date and counts are shown on their own.
            'incidentNotes' => InventoryVariance::lastRemark($ob->incident_notes),
            'dueDate' => $ob->due_date ? $ob->due_date->toIso8601String() : null,
            'createdAt' => $ob->created_at->toIso8601String(),
            'updatedAt' => $ob->updated_at->toIso8601String(),
            'events' => $events->map(fn ($e) => [
                'id' => (string) $e->id,
                'type' => $e->type,
                'actorName' => $e->actor_name,
                'actorRole' => $e->actor_role,
                'quantity' => $e->quantity,
                'unitPrice' => $e->unit_price,
                'totalValue' => $e->total_value,
                'oldValue' => $e->old_value,
                'newValue' => $e->new_value,
                'note' => $e->type === 'opened' ? InventoryVariance::lastRemark($e->note) : $e->note,
                'reference' => $e->reference,
                'photoUrl' => $e->photo_url,
                'createdAt' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /** Class, instructor, photo and size for a page of cases, in three queries. */
    private function obligationContext($obligations): array
    {
        $itemIds = $obligations->pluck('item_id')->filter()->unique();
        $items = InventoryItem::withTrashed()->whereIn('id', $itemIds)->get(['id', 'picture', 'specification'])->keyBy('id');
        return [
            'requests' => BorrowRequest::with(['classCode', 'instructor'])
                ->whereIn('id', $obligations->pluck('borrow_request_id')->filter()->unique())
                ->get()->keyBy('id')->all(),
            'walkIns' => \App\Models\WalkInTransaction::whereIn('id', $obligations->pluck('walk_in_transaction_id')->filter()->unique())
                ->get(['id', 'reference', 'email', 'student_identifier', 'class_code'])->keyBy('id')->all(),
            'pictures' => $items->map(fn ($i) => $i->picture)->all(),
            'specs' => $items->map(fn ($i) => $i->specification)->all(),
        ];
    }

    private function obligationWith(): array
    {
        return ReplacementCases::ready() ? ['student', 'events'] : ['student'];
    }

    public function getObligations(Request $request)
    {
        $query = ReplacementObligation::query()->with($this->obligationWith());

        $user = auth()->user();

        // Students see their own cases; instructors the cases from their classes.
        if ($user->role === 'student') {
            $query->where('student_id', $user->id);
        } else {
            if ($user->role === 'instructor') {
                ReplacementCases::scopeForInstructor($query, $user);
            }
            if ($request->filled('studentId')) {
                $query->where('student_id', $request->studentId);
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('itemId')) {
            $query->where('item_id', $request->itemId);
        }

        $total = $query->count();
        $limit = max(1, $request->integer('limit', 50));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $obligations = $query->orderBy('created_at', 'desc')
                             ->skip(($page - 1) * $limit)
                             ->take($limit)
                             ->get();
        $context = $this->obligationContext($obligations);

        return response()->json([
            'obligations' => $obligations->map(fn($o) => $this->transformObligation($o, $context)),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages
        ]);
    }

    public function getObligationById($id)
    {
        $ob = ReplacementObligation::with($this->obligationWith())->find($id);
        if (!$ob) {
            return response()->json(['error' => 'Replacement obligation not found'], 404);
        }
        $user = auth()->user();
        $allowed = $user->role === 'student' ? (string) $ob->student_id === (string) $user->id : ReplacementCases::canFollowUp($user, $ob);
        if (!$allowed) {
            return response()->json(['error' => 'You cannot view this replacement case.'], 403);
        }
        return response()->json([
            'obligation' => $this->transformObligation($ob, $this->obligationContext(collect([$ob])))
        ]);
    }

    /** A case staff may follow up, still open, or the error to return. */
    private function openCaseFor($id)
    {
        $ob = ReplacementObligation::find($id);
        if (!$ob) {
            return [null, response()->json(['error' => 'Replacement case not found'], 404)];
        }
        if (!ReplacementCases::canFollowUp(auth()->user(), $ob)) {
            return [null, response()->json(['error' => 'Only staff following this class can change this case.'], 403)];
        }
        if ($ob->status !== 'pending') {
            return [null, response()->json(['error' => 'This case is already settled.', 'code' => 'WRONG_STAGE'], 409)];
        }
        return [$ob, null];
    }

    private function freshCase(ReplacementObligation $ob): array
    {
        $ob = ReplacementObligation::with($this->obligationWith())->find($ob->id);
        return $this->transformObligation($ob, $this->obligationContext(collect([$ob])));
    }

    /** PATCH /replacement-obligations/{id}/ratio: any staff on the class; saved with who and why. */
    public function changeRatio(Request $request, $id)
    {
        [$ob, $error] = $this->openCaseFor($id);
        if ($error) return $error;

        $validator = Validator::make($request->all(), [
            'ratio' => 'required|integer|min:1|max:' . ReplacementObligation::MAX_RATIO,
            'reason' => 'required|string|min:3|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Pick a ratio from 1 to ' . ReplacementObligation::MAX_RATIO . ' and say why.', 'details' => $validator->errors()], 400);
        }

        $ratio = (int) $request->ratio;
        $old = (int) ($ob->ratio ?? 1);
        if ($ratio === $old) {
            return response()->json(['error' => 'That is already the ratio.'], 400);
        }
        $owed = (int) $ob->quantity * $ratio;
        if ($owed < (int) $ob->amount_paid) {
            return response()->json(['error' => "{$ob->amount_paid} pieces are already received, more than {$owed}. Pick a higher ratio."], 400);
        }

        DB::transaction(function () use ($ob, $ratio, $old, $owed, $request) {
            $ob->ratio = $ratio;
            $ob->amount = $owed;
            $ob->updated_by = auth()->id();
            // A lower ratio can leave nothing more to bring.
            if ($ob->amount_paid >= $ob->amount) {
                $ob->status = 'replaced';
                $ob->resolution_date = Carbon::now();
            }
            $ob->save();
            ReplacementCases::log($ob, 'ratio', auth()->user(), [
                'old_value' => (string) $old,
                'new_value' => (string) $ratio,
                'quantity' => $owed,
                'note' => trim($request->reason),
            ]);
        });
        if ($ob->status === 'replaced') {
            $this->reconcileRequest($ob->borrow_request_id);
            $this->reconcileWalkIn($ob->walk_in_transaction_id);
        }
        BorrowRequest::whereKey($ob->borrow_request_id)->first()?->touch();

        return response()->json(['obligation' => $this->freshCase($ob)]);
    }

    /** PATCH /replacement-obligations/{id}/price: this case only; saved with who and why. */
    public function changePrice(Request $request, $id)
    {
        [$ob, $error] = $this->openCaseFor($id);
        if ($error) return $error;

        $validator = Validator::make($request->all(), [
            'unitPrice' => 'required|numeric|min:0|max:9999999',
            'reason' => 'required|string|min:3|max:500',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Enter a price and say why.', 'details' => $validator->errors()], 400);
        }

        $old = $ob->unit_price;
        $price = round((float) $request->unitPrice, 2);
        $ob->unit_price = $price;
        $ob->updated_by = auth()->id();
        $ob->save();
        ReplacementCases::log($ob, 'price', auth()->user(), [
            'old_value' => $old !== null ? (string) $old : null,
            'new_value' => (string) $price,
            'unit_price' => $price,
            'total_value' => round($price * (int) $ob->amount, 2),
            'note' => trim($request->reason),
        ]);
        BorrowRequest::whereKey($ob->borrow_request_id)->first()?->touch();

        return response()->json(['obligation' => $this->freshCase($ob)]);
    }

    /** POST /replacement-obligations/{id}/ping: a notification and email to the student. */
    public function pingStudent(Request $request, $id)
    {
        [$ob, $error] = $this->openCaseFor($id);
        if ($error) return $error;

        $validator = Validator::make($request->all(), [
            'message' => 'required|string|min:3|max:1000',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Write a short message for the student.'], 400);
        }

        // A walk-in guest has no account to notify.
        if (!$ob->student_id) {
            return response()->json(['error' => 'This borrower has no account to ping. Contact them directly.'], 409);
        }

        $message = trim($request->message);
        ReplacementCases::ping($ob, auth()->user(), $message);
        ReplacementCases::log($ob, 'ping', auth()->user(), ['note' => $message]);
        $ob->touch();

        return response()->json(['obligation' => $this->freshCase($ob)]);
    }

    public function resolveObligation(Request $request, $id)
    {
        // Receiving a replacement adds stock and can lift a student's
        // borrowing hold, so only the lab's stock keepers may record it.
        $actor = auth()->user();
        if (!$actor || !in_array($actor->role, ['custodian', 'admin', 'superadmin'], true)) {
            return response()->json(['error' => 'Only the custodian can record a received replacement.'], 403);
        }

        $ob = ReplacementObligation::find($id);
        if (!$ob) {
            return response()->json(['error' => 'Replacement obligation not found'], 404);
        }
        if ($ob->status !== 'pending') {
            return response()->json(['error' => 'This replacement has already been received.', 'code' => 'WRONG_STAGE'], 409);
        }

        $validator = Validator::make($request->all(), [
            'resolutionType' => 'required|in:replacement',
            'amountPaid' => 'sometimes|required|integer|min:1',
            'resolutionNotes' => 'nullable|string|max:1000',
            'paymentReference' => 'nullable|string',
            // Uploaded through the inventory image upload (our Cloudinary account).
            'photoUrl' => array_merge(\App\Services\StorageService::imageUrlRules(), ['max:500']),
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        DB::beginTransaction();
        $ob = ReplacementObligation::lockForUpdate()->find($id);
        if ($ob->status !== 'pending') {
            DB::rollBack();
            return response()->json(['error' => 'This replacement has already been received.', 'code' => 'WRONG_STAGE'], 409);
        }
        $remaining = max(0, $ob->amount - $ob->amount_paid);
        $amountPaidInput = $request->integer('amountPaid', $remaining);

        // A custodian may accept more than was owed. Only the debt counts as
        // paid; the rest is extra stock.
        $tracksSurplus = Schema::hasColumn('replacement_obligations', 'surplus_quantity');
        $settled = $tracksSurplus ? min($amountPaidInput, $remaining) : $amountPaidInput;
        $surplus = $amountPaidInput - $settled;

        $ob->amount_paid += $settled;
        if ($tracksSurplus) {
            $ob->surplus_quantity += $surplus;
        }
        $ob->resolution_type = $request->resolutionType;
        $ob->resolution_notes = $request->resolutionNotes;
        $ob->updated_by = $user->id;

        // Like a deed of donation: each receipt keeps a reference, the price
        // a piece and the total value of what was handed in.
        $reference = ReplacementCases::ready() ? ReplacementCases::newReceiptReference() : null;
        $ob->payment_reference = $request->paymentReference ?: $reference;

        if ($ob->amount_paid >= $ob->amount) {
            $ob->status = 'replaced';
            $ob->resolution_date = Carbon::now();
        }
        $ob->save();

        $price = $ob->unit_price !== null ? (float) $ob->unit_price : null;
        ReplacementCases::log($ob, 'received', $user, [
            'quantity' => $amountPaidInput,
            'unit_price' => $price,
            'total_value' => $price !== null ? round($price * $amountPaidInput, 2) : null,
            'old_value' => (string) ($ob->amount_paid - $settled),
            'new_value' => (string) $ob->amount_paid,
            'note' => $request->resolutionNotes,
            'reference' => $reference,
            'photo_url' => $request->photoUrl,
        ]);

        // Increment stock in inventory since item is replaced/returned
        if ($ob->item_id) {
            if (InventoryItem::withTrashed()->whereKey($ob->item_id)->exists()) {
                StockLedger::move((int) $ob->item_id, (int) $amountPaidInput, 'replacement_received', [
                    'reason' => ($surplus > 0
                        ? "Replacement received ({$surplus} more than owed)"
                        : 'Replacement received for a ' . ($ob->type === 'missing' ? 'missing' : 'damaged') . ' item')
                        . ($reference ? " · {$reference}" : ''),
                    'sourceType' => 'replacement',
                    'sourceId' => $ob->id,
                    'sourceLabel' => $ob->sourceCode(),
                ]);
            }
        }

        DB::commit();

        // Reconcile borrow request status
        $this->reconcileRequest($ob->borrow_request_id);
        $this->reconcileWalkIn($ob->walk_in_transaction_id);

        return response()->json([
            'success' => true,
            'message' => 'Replacement obligation updated successfully',
            'settled' => $settled,
            'surplus' => $surplus,
            'reference' => $reference,
        ]);
    }

    public function reconcile()
    {
        // Resolving cases changes request statuses: custodian work.
        $user = auth()->user();
        if (!$user || !in_array($user->role, ['custodian', 'admin', 'superadmin'], true)) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $reconciled = 0;

        // Request pages call this on every load, and there is almost never
        // anything to do. One query finds the requests that actually need
        // resolving, instead of loading every unresolved request and checking
        // each in turn.
        $ids = BorrowRequest::where('status', 'missing')
            ->whereNotIn(
                'id',
                // Walk-in cases have no request; a NULL here would make
                // NOT IN match nothing at all.
                ReplacementObligation::where('status', 'pending')->whereNotNull('borrow_request_id')->select('borrow_request_id')
            )
            ->pluck('id');

        foreach ($ids as $id) {
            if ($this->reconcileRequest($id)) {
                $reconciled++;
            }
        }

        return response()->json(['reconciled' => $reconciled]);
    }

    /** A walk-in whose cases are all settled reads Resolved, like a request. */
    private function reconcileWalkIn($walkInId): bool
    {
        if (!$walkInId) return false;
        $walkIn = \App\Models\WalkInTransaction::find($walkInId);
        if (!$walkIn || $walkIn->status !== 'missing') return false;
        if (ReplacementObligation::where('walk_in_transaction_id', $walkInId)->where('status', 'pending')->exists()) return false;
        $walkIn->status = 'resolved';
        $walkIn->save();
        return true;
    }

    private function reconcileRequest($borrowRequestId)
    {
        if (!$borrowRequestId) return false;
        $req = BorrowRequest::find($borrowRequestId);
        if (!$req) return false;

        // Check if there are any pending replacement obligations left
        $hasPending = ReplacementObligation::where('borrow_request_id', $borrowRequestId)
            ->where('status', 'pending')
            ->exists();

        // If no pending obligations, transition status to resolved
        if (!$hasPending && $req->status === 'missing') {
            $req->status = 'resolved';
            $req->resolved_at = Carbon::now();
            $req->save();

            BorrowRequestEvent::record($req, 'resolved', auth()->user());

            return true;
        }

        return false;
    }

    public function streamObligations()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'replacement_obligation_change' => [ChangeSignatures::class, 'replacementObligations'],
        ], auth()->user());
    }
}

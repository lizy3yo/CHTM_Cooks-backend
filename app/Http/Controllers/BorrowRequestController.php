<?php

namespace App\Http\Controllers;

use App\Services\StockLedger;
use App\Services\ReplacementCases;
use Illuminate\Http\Request;
use App\Models\BorrowRequest;
use App\Models\BorrowRequestItem;
use App\Models\BorrowRequestEvent;
use App\Models\InventoryItem;
use App\Models\InventoryActivityLog;
use App\Models\ClassCode;
use App\Models\ReplacementObligation;
use App\Models\Notification;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\AvailabilityService;
use App\Services\BorrowRequestExpiry;
use App\Services\OverdueEnforcement;
use App\Services\DeltaQuery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Carbon\Carbon;
use App\Services\SystemSettings;
use DB;
use App\Services\ChangeSignatures;
use App\Services\StreamService;

class BorrowRequestController extends Controller
{
    private function transformUserSummary($user)
    {
        if (!$user)
            return null;
        return [
            'id' => (string) $user->id,
            'email' => $user->email,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
            'profilePhotoUrl' => $user->profile_photo_url,
            'fullName' => $user->first_name . ' ' . $user->last_name,
            'yearLevel' => $user->year_level,
            'block' => $user->block,
        ];
    }

    /**
     * @param BorrowRequest|\stdClass $req
     * @return array
     */
    private function transformBorrowRequest($req)
    {
        $items = $req->items->map(function ($item) {
            $inspection = null;
            if ($item->inspection_status) {
                $inspector = $item->inspector;
                $inspection = array_merge([
                    'status' => $item->inspection_status,
                    'inspectedAt' => $item->inspection_date ? $item->inspection_date->toIso8601String() : null,
                    'inspectedBy' => (string) $item->inspected_by,
                    'inspectedByName' => $inspector ? trim($inspector->first_name . ' ' . $inspector->last_name) : null,
                    'notes' => $item->inspection_notes,
                    'replacementQuantity' => $item->replacement_quantity,
                    'dueDate' => $item->due_date ? $item->due_date->toIso8601String() : null,
                ], $this->inspectionUnits($item));
            }

            return [
                'itemId' => (string) $item->item_id,
                'name' => $item->name,
                'quantity' => (int) $item->quantity,
                'category' => $item->category,
                // The size: several pieces of equipment share one name.
                'specification' => self::sizeOf((int) $item->item_id),
                'picture' => $item->picture,
                'inspection' => $inspection
            ];
        })->toArray();

        return [
            'id' => (string) $req->id,
            'studentId' => (string) $req->student_id,
            'instructorId' => $req->instructor_id ? (string) $req->instructor_id : null,
            'custodianId' => $req->custodian_id ? (string) $req->custodian_id : null,
            'classCodeId' => (string) $req->class_code_id,
            'student' => $this->transformUserSummary($req->student),
            'instructor' => $this->transformUserSummary($req->instructor),
            'custodian' => $this->transformUserSummary($req->custodian),
            'items' => $items,
            'purpose' => $req->purpose,
            'usageLocation' => $req->usage_location,
            'borrowDate' => $req->borrow_date ? $req->borrow_date->toIso8601String() : null,
            'returnDate' => $req->return_date ? $req->return_date->toIso8601String() : null,
            'status' => $req->status,
            'rejectReason' => $req->reject_reason,
            'rejectionNotes' => $req->rejection_notes,
            'appealReason' => $req->appeal_reason,
            'appealedAt' => $req->appealed_at ? $req->appealed_at->toIso8601String() : null,
            'appealCount' => (int) $req->appeal_count,
            'approvedAt' => $req->approved_at ? $req->approved_at->toIso8601String() : null,
            'rejectedAt' => $req->rejected_at ? $req->rejected_at->toIso8601String() : null,
            'releasedAt' => $req->released_at ? $req->released_at->toIso8601String() : null,
            'pickedUpAt' => $req->picked_up_at ? $req->picked_up_at->toIso8601String() : null,
            'returnedAt' => $req->returned_at ? $req->returned_at->toIso8601String() : null,
            'expiredAt' => $req->expired_at ? $req->expired_at->toIso8601String() : null,
            'cancelledAt' => $req->cancelled_at ? $req->cancelled_at->toIso8601String() : null,
            'cancelledBy' => $this->transformUserSummary($req->canceller),
            'missingAt' => $req->missing_at ? $req->missing_at->toIso8601String() : null,
            'resolvedAt' => $req->resolved_at ? $req->resolved_at->toIso8601String() : null,
            'lastReminderAt' => $req->last_reminder_at ? $req->last_reminder_at->toIso8601String() : null,
            'reminderCount' => (int) $req->reminder_count,
            'overdueNoticeSentAt' => $req->overdue_notice_sent_at ? $req->overdue_notice_sent_at->toIso8601String() : null,
            'events' => $this->transformEvents($req),
            'createdAt' => $req->created_at->toIso8601String(),
            'updatedAt' => $req->updated_at->toIso8601String(),
        ];
    }

    /** Sizes by equipment id, read once per request (lists hold up to 1000 requests). */
    private static function sizeOf(int $itemId): ?string
    {
        $sizes = app()->bound('request.equipment-sizes') ? app('request.equipment-sizes') : null;
        if ($sizes === null) {
            $sizes = InventoryItem::withTrashed()->pluck('specification', 'id');
            app()->instance('request.equipment-sizes', $sizes);
        }

        return $sizes[$itemId] ?? null;
    }

    private static ?bool $hasInspectionDetail = null;

    /** False until the inspection-detail migration has run. */
    private static function hasInspectionDetail(): bool
    {
        return self::$hasInspectionDetail ??= Schema::hasColumn('borrow_request_items', 'good_quantity');
    }

    /**
     * Unit counts, the custodian's note and evidence photos for an inspected
     * line. Lines inspected before these were stored fall back to the single
     * status: the whole affected quantity is counted under it.
     */
    private function inspectionUnits($item): array
    {
        $quantity = (int) $item->quantity;

        if (self::hasInspectionDetail() && $item->good_quantity !== null) {
            return [
                'goodQuantity' => (int) $item->good_quantity,
                'damagedQuantity' => (int) $item->damaged_quantity,
                'missingQuantity' => (int) $item->missing_quantity,
                'overReturnedQuantity' => (int) $item->over_returned_quantity,
                'remarks' => $item->inspection_remarks,
                'photos' => $item->inspection_photos ?? [],
            ];
        }

        $affected = $item->inspection_status === 'good'
            ? 0
            : min($quantity, (int) ($item->replacement_quantity ?? $quantity));

        return [
            'goodQuantity' => $quantity - $affected,
            'damagedQuantity' => $item->inspection_status === 'damaged' ? $affected : 0,
            'missingQuantity' => $item->inspection_status === 'missing' ? $affected : 0,
            'overReturnedQuantity' => 0,
            'remarks' => null,
            'photos' => [],
        ];
    }

    /** The request's history for the timeline: what happened, when, and who did it. */
    private function transformEvents($req): array
    {
        if (!BorrowRequestEvent::available()) {
            return [];
        }

        return $req->events->map(fn ($e) => [
            'event' => $e->event,
            'at' => $e->occurred_at->toIso8601String(),
            'actorId' => $e->actor_id ? (string) $e->actor_id : null,
            'actorName' => $e->actor_name,
            'actorRole' => $e->actor_role,
            'notes' => $e->notes,
            'outcome' => $e->metadata['outcome'] ?? null,
        ])->values()->all();
    }

    /** Relations every request response needs. */
    private function requestRelations(): array
    {
        $relations = ['student', 'instructor', 'custodian', 'canceller', 'items', 'items.inspector'];
        if (BorrowRequestEvent::available()) {
            $relations[] = 'events';
        }
        return $relations;
    }

    /** Roles that run the storeroom: release, pickup, check-in, inspection. */
    private const STAFF_ROLES = ['custodian', 'admin', 'superadmin'];

    private function forbidden()
    {
        return response()->json(['error' => 'You do not have permission to perform this action.'], 403);
    }

    /** Statuses before the items leave the lab. */
    private const BEFORE_PICKUP = ['pending_instructor', 'pending_appeal', 'approved_instructor', 'ready_for_pickup'];

    private const STATUS_WORDS = [
        'pending_instructor' => 'under review',
        'pending_appeal' => 'under appeal',
        'approved_instructor' => 'being prepared',
        'ready_for_pickup' => 'ready for pickup',
        'borrowed' => 'borrowed',
        'pending_return' => 'waiting for its return check',
        'returned' => 'returned',
        'missing' => 'marked missing',
        'resolved' => 'resolved',
        'rejected' => 'declined',
        'cancelled' => 'cancelled',
        'expired' => 'expired',
    ];

    /**
     * Each step runs only from the right stage, so a double click, a stale
     * screen or a replayed offline action can't repeat it (and move stock
     * twice) or run it out of order.
     */
    private function wrongStage(BorrowRequest $req, array $allowed, string $action): ?\Illuminate\Http\JsonResponse
    {
        if (in_array($req->status, $allowed, true)) {
            return null;
        }
        $now = self::STATUS_WORDS[$req->status] ?? str_replace('_', ' ', (string) $req->status);
        return response()->json([
            'error' => "This request can't be {$action} because it is {$now}. Refresh to see its latest status.",
            'code' => 'WRONG_STAGE',
            'status' => $req->status,
        ], 409);
    }

    private function isOwner($user, BorrowRequest $req): bool
    {
        return $user->role === 'student' && (string) $req->student_id === (string) $user->id;
    }

    private function isStaff($user, BorrowRequest $req): bool
    {
        return in_array($user->role, self::STAFF_ROLES, true);
    }

    /** The assigned instructor, or any instructor teaching the request's class. */
    private function isResponsibleInstructor($user, BorrowRequest $req): bool
    {
        if ($user->role !== 'instructor') {
            return false;
        }
        if ((string) $req->instructor_id === (string) $user->id) {
            return true;
        }
        return DB::table('class_code_instructor')
            ->where('user_id', $user->id)
            ->where('class_code_id', $req->class_code_id)
            ->exists();
    }

    /** Same visibility rules as list(): students see their own, instructors their classes. */
    private function canView($user, BorrowRequest $req): bool
    {
        if ($user->role === 'student') {
            return $this->isOwner($user, $req);
        }
        if ($user->role === 'instructor') {
            return $this->isResponsibleInstructor($user, $req);
        }
        return $this->isStaff($user, $req);
    }

    /** Approving or declining: the class's instructor, or an admin or superadmin for any class. */
    private function canReview($user, BorrowRequest $req): bool
    {
        return in_array($user->role, ['superadmin', 'admin'], true) || $this->isResponsibleInstructor($user, $req);
    }

    /** The student who sent it, or an admin or superadmin for any request. */
    private function canCancel($user, BorrowRequest $req): bool
    {
        return in_array($user->role, ['superadmin', 'admin'], true) || $this->isOwner($user, $req);
    }

    private function canReturn($user, BorrowRequest $req): bool
    {
        return $this->isOwner($user, $req) || $this->isStaff($user, $req);
    }

    private function createNotification($userId, $role, $type, $title, $message, $requestId = null, $metadata = null)
    {
        Notification::create([
            'user_id' => $userId,
            'audience_role' => $role,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'borrow_request_id' => $requestId,
            'metadata' => $metadata,
            'is_read' => false
        ]);
    }

    /**
     * True for the first caller in each interval, across all workers.
     * `Cache::add` is atomic, so concurrent reads cannot both run the sweep.
     */
    private function sweepIsDue(): bool
    {
        $interval = (int) config('realtime.sweep_interval_seconds', 60);

        if ($interval <= 0) {
            return true;
        }

        try {
            return Cache::add('borrow-requests:read-sweep', 1, $interval);
        } catch (\Throwable $e) {
            // Without a working cache, fall back to sweeping on every read.
            return true;
        }
    }

    public function list(Request $request)
    {
        // The scheduler runs these sweeps hourly; reads run them too so a
        // deployment without it still catches up. They are housekeeping, and
        // this list is the busiest read in the app (every open request page
        // re-reads it on each change), so they run at most once per interval
        // rather than on every call. A failure is reported but must never
        // block the list itself, which every role depends on.
        try {
            if ($this->sweepIsDue()) {
                BorrowRequestExpiry::sweep();
                OverdueEnforcement::sweep();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $query = BorrowRequest::query()->with($this->requestRelations());

        $user = auth()->user();

        // Scope by user role
        if ($user->role === 'student') {
            $query->where('student_id', $user->id);
        } elseif ($user->role === 'instructor') {
            // Instructors see requests assigned to them, or requests from their class codes
            $classCodeIds = DB::table('class_code_instructor')->where('user_id', $user->id)->pluck('class_code_id');
            $query->where(function ($q) use ($user, $classCodeIds) {
                $q->where('instructor_id', $user->id)
                    ->orWhereIn('class_code_id', $classCodeIds);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('statuses')) {
            $statuses = explode(',', $request->statuses);
            $query->whereIn('status', $statuses);
        }

        if ($request->filled('search')) {
            $searchVal = trim((string) $request->search);
            $like = '%' . mb_strtolower($searchVal) . '%';
            // A request code (REQ-00012 or 12) matches that request too.
            $idMatch = preg_match('/^(?:req-?)?0*(\d+)$/i', $searchVal, $m) ? (int) $m[1] : null;
            $query->where(function ($q) use ($like, $idMatch) {
                $q->whereRaw('LOWER(purpose) LIKE ?', [$like])
                    ->orWhereHas('student', function ($sq) use ($like) {
                        $sq->whereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$like]);
                        // "juan dela cruz": first word in the first name, the rest in the last name
                        $words = preg_split('/\s+/', trim(trim($like, '%')), 2);
                        if (count($words) === 2) {
                            $sq->orWhere(fn ($n) => $n->whereRaw('LOWER(first_name) LIKE ?', [$words[0] . '%'])
                                ->whereRaw('LOWER(last_name) LIKE ?', [$words[1] . '%']));
                        }
                    })
                    ->orWhereHas('items', fn ($iq) => $iq->whereRaw('LOWER(name) LIKE ?', [$like]));
                if ($idMatch) $q->orWhere('id', $idMatch);
            });
        }

        // Created-date range (yyyy-mm-dd, inclusive), used by Processed Transactions.
        if ($from = \App\Helpers\SafeDate::parse($request->input('from'))) {
            $query->where('created_at', '>=', $from->startOfDay());
        }
        if ($to = \App\Helpers\SafeDate::parse($request->input('to'))) {
            $query->where('created_at', '<=', $to->endOfDay());
        }

        // `since` narrows this to rows the caller has not seen; `total` still
        // describes the whole visible set so the client can detect deletions.
        ['total' => $total, 'isDelta' => $isDelta] = DeltaQuery::apply($query, $request);

        $limit = max(1, $request->integer('limit', 20));
        $page = $request->integer('page', 1);
        $pages = max(1, ceil($total / $limit));

        $sortBy = $request->input('sortBy', 'createdAt') === 'returnDate' ? 'return_date' : 'created_at';
        $requests = $query->orderBy($sortBy, 'desc')
            ->skip(($page - 1) * $limit)
            ->take($limit)
            ->get();

        return response()->json([
            'requests' => $requests->map(fn($r) => $this->transformBorrowRequest($r)),
            'total' => $total,
            'page' => $page,
            'limit' => $limit,
            'pages' => $pages,
            'isDelta' => $isDelta,
            'syncedAt' => now()->toIso8601String()
        ]);
    }

    public function getById($id)
    {
        $req = BorrowRequest::with($this->requestRelations())->find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->canView(auth()->user(), $req)) {
            return $this->forbidden();
        }
        return response()->json($this->transformBorrowRequest($req));
    }

    // create() is split into the helpers below so each stays small enough for
    // static analysis (Intelephense gives up type inference on large methods).
    public function create(Request $request)
    {
        // Only students borrow through requests (staff use walk-ins).
        $user = auth()->user();
        if (!$user || $user->role !== 'student') {
            return $this->forbidden();
        }

        $invalid = $this->validateCreateInput($request);
        if ($invalid) {
            return $invalid;
        }

        // The student's row is locked first, so two submits at the same moment
        // (a double click, two tabs) are checked one after the other and only
        // one becomes the open request.
        $result = DB::transaction(function () use ($request, $user) {
            User::whereKey($user->id)->lockForUpdate()->first();
            return $this->storeRequest($request, $user);
        });
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        BorrowRequestEvent::record($result, 'submitted', $user);

        // Send notifications
        NotificationService::notifyBorrowRequestLifecycle($result, 'submitted');

        return response()->json($this->transformBorrowRequest($result), 201);
    }

    /**
     * The checks and writes of create(), run while the student's row is
     * locked. Returns the new request, or the response that refuses it.
     */
    private function storeRequest(Request $request, User $user): BorrowRequest|\Illuminate\Http\JsonResponse
    {
        $blocked = $this->borrowingBlockedResponse($user);
        if ($blocked) {
            return $blocked;
        }

        // A request goes to one of the student's own classes.
        $enrolled = DB::table('class_code_student')
            ->where('class_code_id', (int) $request->classCodeId)
            ->where('user_id', $user->id)
            ->exists();
        if (!$enrolled) {
            return response()->json(['error' => 'You can only request equipment for a class you are enrolled in.', 'code' => 'NOT_IN_CLASS'], 403);
        }

        // Get class instructors to route the request to
        $class = ClassCode::with('instructors')->find($request->classCodeId);
        if (!$class->is_active || $class->is_archived) {
            return response()->json(['error' => 'This class is closed, so it no longer takes equipment requests.', 'code' => 'CLASS_CLOSED'], 403);
        }
        $instructorId = $class->instructors->first()?->id;

        // Availability is judged against the booked day, not today's shelf count:
        // units out on loan today may well be back by then, and units booked for
        // that day are unavailable even while still on the shelf.
        //
        // Every line is checked before anything is written — bailing out midway
        // would leave an empty pending request behind, which then blocks the
        // student from submitting again.
        $requestedIds = collect($request->items)->pluck('itemId')->map(fn ($id) => (int) $id)->all();
        $inventory = InventoryItem::whereIn('id', $requestedIds)->get();
        $pickupAt = self::labTime($request->borrowDate);
        $returnAt = self::labTime($request->returnDate);
        $bookedDate = $pickupAt->toDateString();

        $shortfall = $this->requestedItemsShortfall($request->items, $inventory, $bookedDate);
        if ($shortfall) {
            return response()->json(['error' => $shortfall], 400);
        }

        $borrowRequest = BorrowRequest::create([
            'student_id' => $user->id,
            'instructor_id' => $instructorId,
            'class_code_id' => $request->classCodeId,
            'purpose' => $request->purpose,
            'usage_location' => $request->usageLocation ?? 'school',
            'borrow_date' => $pickupAt->copy()->utc(),
            'return_date' => $returnAt->copy()->utc(),
            'status' => 'pending_instructor',
            'created_by' => $user->id,
        ]);

        // Create borrow request items
        foreach ($request->items as $itemInput) {
            $invItem = $inventory->firstWhere('id', (int) $itemInput['itemId']);

            BorrowRequestItem::create([
                'borrow_request_id' => $borrowRequest->id,
                'item_id' => $invItem->id,
                'name' => $invItem->name,
                'quantity' => $itemInput['quantity'],
                'category' => $invItem->category,
                'picture' => $invItem->picture,
            ]);
        }

        return $borrowRequest;
    }

    /**
     * Moves a request to its next step while its row is locked, so a double
     * click or two people acting at once does the step (and sends its emails)
     * only once. Returns the refusal when the request is no longer at a stage
     * this step starts from; otherwise $req is the saved request.
     */
    private function advance(BorrowRequest &$req, array $from, string $doing, callable $change): ?\Illuminate\Http\JsonResponse
    {
        return DB::transaction(function () use (&$req, $from, $doing, $change) {
            $req = BorrowRequest::lockForUpdate()->find($req->id);
            if ($wrong = $this->wrongStage($req, $from, $doing)) {
                return $wrong;
            }
            $change($req);
            $req->save();
            return null;
        });
    }

    /**
     * The days a student may book: from the day after tomorrow to the end of
     * the day maxAdvanceDays ahead (never earlier than the first day).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function bookingWindow(): array
    {
        $ahead = (int) (SystemSettings::get(SystemSettings::BORROWING)['value']['maxAdvanceDays'] ?? 3);
        // Days are counted on the lab's calendar (Manila), not the server's UTC
        // clock, so early-morning requests get the same days the students see.
        $today = Carbon::today('Asia/Manila');
        $earliest = $today->copy()->addDays(2);
        $latest = $today->copy()->addDays(max(2, $ahead))->endOfDay();

        return [$earliest, $latest];
    }

    /**
     * The moment the student picked, on the lab's clock. The form sends "8:00"
     * with no time zone, which means 8:00 AM in the lab (Manila), not on the
     * server's UTC clock. A value that names its own zone keeps it.
     */
    private static function labTime(string $value): Carbon
    {
        return Carbon::parse($value, 'Asia/Manila')->timezone('Asia/Manila');
    }

    /**
     * Validates a new borrow request. Returns the 400 response to send, or
     * null when the input is acceptable.
     */
    private function validateCreateInput(Request $request): ?\Illuminate\Http\JsonResponse
    {
        // Bookings open on the day after tomorrow (no same-day or next-day
        // requests) and close maxAdvanceDays ahead (Borrowing settings, default 3: two days).
        // The student form enforces the same window, but a stale page or a
        // direct API call would otherwise slip past it.
        [$earliestDay, $latestDay] = self::bookingWindow();
        $earliestBorrow = $earliestDay->toIso8601String();
        $latestBorrow = $latestDay->toIso8601String();

        $validator = Validator::make($request->all(), [
            'classCodeId' => 'required|integer|exists:class_codes,id',
            'purpose' => 'required|string',
            'usageLocation' => 'nullable|string|in:school,outdoor',
            'borrowDate' => [
                'required',
                'date',
                'after_or_equal:' . $earliestBorrow,
                'before_or_equal:' . $latestBorrow,
            ],
            'returnDate' => 'required|date|after:borrowDate',
            'items' => 'required|array',
            'items.*.itemId' => 'required|integer|exists:inventory_items,id',
            'items.*.quantity' => 'required|integer|min:1'
        ], [
            'borrowDate.after_or_equal' => 'Book at least two days ahead. The earliest day you can choose is ' . $earliestDay->format('D, M j') . '.',
            'borrowDate.before_or_equal' => 'Requests can be booked up to ' . $latestDay->format('D, M j') . '.',
        ]);

        if ($validator->fails()) {
            // Surface the booking-window message directly — the client shows
            // `error`, so a generic "Validation failed" would hide the reason.
            $dateError = $validator->errors()->first('borrowDate');

            return response()->json([
                'error' => $dateError ?: 'Validation failed',
                'details' => $validator->errors()
            ], 400);
        }

        return null;
    }

    /**
     * Account-level reasons a student may not submit a new request right now.
     * Returns the 403 response to send, or null when borrowing is allowed.
     */
    private function borrowingBlockedResponse(User $user): ?\Illuminate\Http\JsonResponse
    {
        // Roster students borrow only while officially enrolled. Accounts with
        // no enrollment status on record (self-registered) are not affected.
        if ($user->role === 'student' && $user->enrollment_status && $user->enrollment_status !== 'Officially Enrolled') {
            return response()->json([
                'error' => "Your enrollment status is \"{$user->enrollment_status}\". Only officially enrolled students can borrow.",
                'code' => 'NOT_ENROLLED',
            ], 403);
        }

        // The 3-day rule: items kept more than three days past their return
        // date put borrowing on hold until they are back.
        $blocking = OverdueEnforcement::blockingRequest($user->id);
        if ($blocking) {
            $itemNames = $blocking->items->pluck('name')->implode(', ');

            return response()->json([
                'error' => "Borrowing is on hold. {$itemNames} was due "
                    . $blocking->return_date->format('M j') . ' and has not been returned. '
                    . 'Return it to the custodian to borrow again.',
                'code' => 'OVERDUE_HOLD',
            ], 403);
        }

        // Check if student has active pending requests
        $hasPending = BorrowRequest::where('student_id', $user->id)
            ->whereIn('status', ['pending_instructor', 'approved_instructor', 'ready_for_pickup', 'borrowed', 'pending_return', 'pending_appeal'])
            ->exists();

        // One request at a time: the next one opens once this one is returned.
        if ($hasPending) {
            return response()->json(['error' => 'You already have a request in progress. You can send a new one after it is returned.', 'code' => 'REQUEST_IN_PROGRESS'], 403);
        }

        // Check if student has active replacement obligations or unresolved missing/damaged items
        $hasUnpaidObligations = ReplacementObligation::where('student_id', $user->id)
            ->where('status', 'pending')
            ->exists();

        $hasUnresolvedMissingRequest = BorrowRequest::where('student_id', $user->id)
            ->where('status', 'missing')
            ->exists();

        if ($hasUnpaidObligations || $hasUnresolvedMissingRequest) {
            return response()->json(['error' => 'You have outstanding replacement obligations for missing or damaged items. Please process and settle them before submitting new borrow requests.'], 403);
        }

        return null;
    }

    /**
     * First requested line that cannot be covered on the booked day, as a
     * ready-to-show message, or null when everything fits. Required items are
     * exempt — they are always issued regardless of stock.
     */
    private function requestedItemsShortfall(array $items, $inventory, string $bookedDate): ?string
    {
        $availability = AvailabilityService::forDates($inventory, [$bookedDate]);

        foreach ($items as $itemInput) {
            $invItem = $inventory->firstWhere('id', (int) $itemInput['itemId']);
            if (!$invItem) {
                return 'One of the requested items no longer exists.';
            }

            $available = $availability[(int) $itemInput['itemId']][$bookedDate]['free'] ?? 0;
            if ($available < $itemInput['quantity'] && !$invItem->is_required) {
                return "Only {$available} × {$invItem->name} available on "
                    . Carbon::parse($bookedDate)->format('M j') . ".";
            }
        }

        return null;
    }

    /**
     * First item on the request that cannot be covered on its booked day.
     * Returns a ready-to-show message, or null when everything fits.
     *
     * Required items are exempt — they are always issued regardless of stock.
     */
    private function findAvailabilityShortfall(BorrowRequest $req): ?string
    {
        $date = Carbon::parse($req->borrow_date)->toDateString();
        $itemIds = $req->items->pluck('item_id')->map(fn ($id) => (int) $id)->all();

        if (empty($itemIds)) {
            return null;
        }

        $inventory = InventoryItem::whereIn('id', $itemIds)->get();
        // Exclude this request so it never counts against itself.
        $availability = AvailabilityService::forDates($inventory, [$date], $req->id);

        foreach ($req->items as $line) {
            $invItem = $inventory->firstWhere('id', $line->item_id);
            if (!$invItem || $invItem->is_required) {
                continue;
            }

            $free = $availability[(int) $line->item_id][$date]['free'] ?? 0;

            if ($free < $line->quantity) {
                return "Only {$free} × {$line->name} still free on "
                    . Carbon::parse($date)->format('M j')
                    . ". Another approved request has taken the rest.";
            }
        }

        return null;
    }

    /**
     * Per-item availability on this request's booked day, so an approver can see
     * what they are about to commit before they commit it.
     */
    public function availability($id)
    {
        $req = BorrowRequest::with('items')->find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->canView(auth()->user(), $req)) {
            return $this->forbidden();
        }

        if (!$req->borrow_date) {
            return response()->json(['date' => null, 'items' => []]);
        }

        $date = Carbon::parse($req->borrow_date)->toDateString();
        $itemIds = $req->items->pluck('item_id')->map(fn ($id) => (int) $id)->all();
        $inventory = InventoryItem::whereIn('id', $itemIds)->get();

        // Exclude this request so it does not count against itself.
        $availability = AvailabilityService::forDates($inventory, [$date], $req->id);

        return response()->json([
            'date' => $date,
            'items' => $req->items->map(function ($line) use ($availability, $date, $inventory) {
                $figures = $availability[(int) $line->item_id][$date] ?? null;
                $invItem = $inventory->firstWhere('id', $line->item_id);

                return [
                    'itemId' => (string) $line->item_id,
                    'name' => $line->name,
                    'requested' => (int) $line->quantity,
                    'free' => $figures['free'] ?? 0,
                    'owned' => $figures['owned'] ?? 0,
                    'delayed' => $figures['delayed'] ?? 0,
                    'isRequired' => (bool) ($invItem->is_required ?? false),
                ];
            })->values(),
        ]);
    }

    public function approve($id)
    {
        $req = BorrowRequest::with('items')->find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->canReview(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $user = auth()->user();

        // Pending requests hold no stock, so availability is settled here: the
        // first approval for a given day takes the units, later ones are told
        // there are none left. The request and its items are locked so two
        // approvals at the same moment can't both take the last units.
        $blocked = DB::transaction(function () use (&$req, $user) {
            // Only locking reads until every lock is held: on MySQL the first
            // plain read fixes what this transaction sees, and an approval
            // finished while waiting here would be missed (overbooking).
            $req = BorrowRequest::lockForUpdate()->find($req->id);
            if ($wrong = $this->wrongStage($req, ['pending_instructor', 'pending_appeal'], 'approved')) {
                return $wrong;
            }
            $req->setRelation('items', $req->items()->lockForUpdate()->get());
            InventoryItem::whereIn('id', $req->items->pluck('item_id')->filter()->all())->orderBy('id')->lockForUpdate()->get();
            if ($req->borrow_date) {
                $shortfall = $this->findAvailabilityShortfall($req);
                if ($shortfall) {
                    return response()->json(['error' => $shortfall], 409);
                }
            }
            $req->status = 'approved_instructor';
            $req->approved_at = Carbon::now();
            $req->updated_by = $user->id;
            $req->save();
            return null;
        });
        if ($blocked) {
            return $blocked;
        }

        BorrowRequestEvent::record($req, 'approved', $user);

        // Notify student and custodians
        NotificationService::notifyBorrowRequestLifecycle($req, 'approved');

        return response()->json($this->transformBorrowRequest($req));
    }

    public function reject(Request $request, $id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->canReview(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Reason is required to reject request'], 400);
        }

        $user = auth()->user();

        $wrong = $this->advance($req, self::BEFORE_PICKUP, 'declined', function (BorrowRequest $r) use ($request, $user) {
            $r->status = 'rejected';
            $r->reject_reason = $request->reason;
            $r->rejection_notes = $request->notes;
            $r->rejected_at = Carbon::now();
            $r->updated_by = $user->id;
        });
        if ($wrong) {
            return $wrong;
        }

        BorrowRequestEvent::record($req, 'rejected', $user, $request->reason);

        // Notify student
        NotificationService::notifyBorrowRequestLifecycle($req, 'rejected', $request->reason . ($request->notes ? ". Notes: {$request->notes}" : ""));

        return response()->json($this->transformBorrowRequest($req));
    }

    public function cancel($id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->canCancel(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $user = auth()->user();

        // Once the items have left the lab, they must come back through a return.
        $wrong = $this->advance($req, self::BEFORE_PICKUP, 'cancelled', function (BorrowRequest $r) use ($user) {
            $r->status = 'cancelled';
            $r->cancelled_at = Carbon::now();
            $r->cancelled_by = $user->id;
            $r->updated_by = $user->id;
        });
        if ($wrong) {
            return $wrong;
        }

        BorrowRequestEvent::record($req, 'cancelled', $user);

        NotificationService::notifyBorrowRequestLifecycle($req, 'cancelled');

        return response()->json($this->transformBorrowRequest($req));
    }

    public function appeal(Request $request, $id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isOwner(auth()->user(), $req)) {
            return $this->forbidden();
        }
        if ($wrong = $this->wrongStage($req, ['rejected'], 'appealed')) {
            return $wrong;
        }

        $validator = Validator::make($request->all(), [
            'reason' => 'required|string'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Appeal reason is required'], 400);
        }

        $targetDate = $req->borrow_date ?? $req->return_date;
        if ($targetDate && Carbon::parse($targetDate)->endOfDay()->isPast()) {
            return response()->json(['error' => 'Appeals are unavailable because the requested borrow date has passed.'], 400);
        }

        $user = auth()->user();

        $wrong = $this->advance($req, ['rejected'], 'appealed', function (BorrowRequest $r) use ($request, $user) {
            $r->status = 'pending_appeal';
            $r->appeal_reason = $request->reason;
            $r->appealed_at = Carbon::now();
            $r->appeal_count += 1;
            $r->updated_by = $user->id;
        });
        if ($wrong) {
            return $wrong;
        }

        BorrowRequestEvent::record($req, 'appealed', $user, $request->reason);

        // Notify instructor
        NotificationService::notifyBorrowRequestLifecycle($req, 'appealed', $request->reason);

        return response()->json($this->transformBorrowRequest($req));
    }

    public function release($id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isStaff(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $user = auth()->user();

        $wrong = $this->advance($req, ['approved_instructor'], 'marked ready for pickup', function (BorrowRequest $r) use ($user) {
            $r->status = 'ready_for_pickup';
            $r->released_at = Carbon::now();
            $r->custodian_id = $user->id;
            $r->updated_by = $user->id;
        });
        if ($wrong) {
            return $wrong;
        }

        BorrowRequestEvent::record($req, 'ready_for_pickup', $user);

        // Notify student
        NotificationService::notifyBorrowRequestLifecycle($req, 'ready_for_pickup');

        return response()->json($this->transformBorrowRequest($req));
    }

    /**
     * Record units handed over that the inventory count could not account for.
     *
     * Written to the activity log so the shortfall is auditable, and counted on
     * the item so a custodian can see and clear it rather than having to notice
     * a silently wrong total.
     */
    private function logStockDiscrepancy(InventoryItem $item, int $shortfall, BorrowRequest $req, ?object $movement = null): void
    {
        $user = auth()->user();

        InventoryActivityLog::create([
            'action' => 'stock_discrepancy',
            'entity_type' => 'item',
            'entity_id' => $item->id,
            'entity_name' => $item->name,
            'user_id' => $user->id ?? null,
            'user_name' => $user ? trim($user->first_name . ' ' . $user->last_name) : 'System',
            'user_role' => $user->role ?? 'system',
            'changes' => [
                'shortfall' => $shortfall,
                'quantityBefore' => $movement ? (int) $movement->quantity_before : (int) $item->getOriginal('quantity'),
                'donationsBefore' => $movement ? (int) $movement->donations_before : (int) $item->getOriginal('donations'),
            ],
            'metadata' => [
                'reason' => 'Pickup exceeded the recorded count',
                'borrowRequestId' => $item->id ? $req->id : null,
                'requestCode' => 'REQ-' . strtoupper(substr((string) $req->id, -6)),
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
            'timestamp' => Carbon::now(),
        ]);
    }

    public function pickup($id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isStaff(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $user = auth()->user();

        // Hand-over: the request is locked and checked so a double click or a
        // replayed action takes the stock only once. Units come off the shelf
        // through the stock ledger (school units first, then donated units);
        // stock never goes below zero, and units handed over beyond the
        // recorded count are kept as a discrepancy for a custodian to check.
        $blocked = DB::transaction(function () use (&$req, $user) {
            $req = BorrowRequest::with('items')->lockForUpdate()->find($req->id);
            if ($wrong = $this->wrongStage($req, ['ready_for_pickup', 'approved_instructor'], 'handed over')) {
                return $wrong;
            }
            $code = 'REQ-' . strtoupper(substr((string) $req->id, -6));
            foreach ($req->items as $borrowItem) {
                $invItem = InventoryItem::lockForUpdate()->find($borrowItem->item_id);
                if (!$invItem) {
                    continue;
                }
                $result = StockLedger::apply($invItem, -((int) $borrowItem->quantity), 'pickup', [
                    'reason' => 'Picked up by the student',
                    'sourceType' => 'borrow_request',
                    'sourceId' => $req->id,
                    'sourceLabel' => $code,
                    'user' => $user,
                ]);
                if ($result['shortfall'] > 0) {
                    $invItem->stock_discrepancy = (int) $invItem->stock_discrepancy + $result['shortfall'];
                    $invItem->save();
                    $this->logStockDiscrepancy($invItem, $result['shortfall'], $req, $result['movement']);
                }
            }
            $req->status = 'borrowed';
            $req->picked_up_at = Carbon::now();
            $req->updated_by = $user->id;
            $req->save();
            return null;
        });
        if ($blocked) {
            return $blocked;
        }

        BorrowRequestEvent::record($req, 'picked_up', $user);

        // Notify student
        NotificationService::notifyBorrowRequestLifecycle($req, 'picked_up');

        return response()->json($this->transformBorrowRequest($req));
    }

    public function markReturned($id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->canReturn(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $user = auth()->user();

        // Only items that have been handed over can be returned.
        $wrong = $this->advance($req, ['borrowed'], 'returned', function (BorrowRequest $r) use ($user) {
            $r->status = 'pending_return';
            $r->returned_at = Carbon::now();
            $r->updated_by = $user->id;
        });
        if ($wrong) {
            return $wrong;
        }

        BorrowRequestEvent::record($req, 'return_initiated', $user);

        // Notify custodians
        NotificationService::notifyBorrowRequestLifecycle($req, 'return_initiated');

        return response()->json($this->transformBorrowRequest($req));
    }

    public function markMissing($id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isStaff(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $user = auth()->user();

        // Only items that left the lab can go missing; locked so it is done once.
        $blocked = DB::transaction(function () use (&$req, $user) {
        $req = BorrowRequest::with('items')->lockForUpdate()->find($req->id);
        if ($wrong = $this->wrongStage($req, BorrowRequest::OUT_STATUSES, 'marked missing')) {
            return $wrong;
        }

        $req->status = 'missing';
        $req->missing_at = Carbon::now();
        $req->updated_by = $user->id;
        $req->save();

        // Create replacement obligations for all items
        foreach ($req->items as $borrowItem) {
            ReplacementCases::open([
                'borrow_request_id' => $req->id,
                'student_id' => $req->student_id,
                'item_id' => $borrowItem->item_id,
                'item_name' => $borrowItem->name,
                'item_category' => $borrowItem->category,
                'quantity' => $borrowItem->quantity,
                'type' => 'missing',
                'status' => 'pending',
                'amount' => $borrowItem->quantity,
                'amount_paid' => 0,
                'resolution_type' => 'replacement',
                'incident_date' => Carbon::now(),
                'incident_notes' => 'Marked missing during return process',
                'due_date' => Carbon::now()->addDays(7),
                'created_by' => $user->id,
            ], $user);
        }
        return null;
        });
        if ($blocked) {
            return $blocked;
        }

        BorrowRequestEvent::record($req, 'missing', $user);

        // Notify student
        NotificationService::notifyBorrowRequestLifecycle($req, 'missing');

        return response()->json($this->transformBorrowRequest($req));
    }

    public function sendOverdueReminder($id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isStaff(auth()->user(), $req)) {
            return $this->forbidden();
        }

        // A return reminder is for equipment still out past its due time.
        if ($req->status !== 'borrowed' || !$req->return_date || $req->return_date->gte(Carbon::now())) {
            return response()->json(['error' => 'Only overdue requests get a return reminder.', 'code' => 'WRONG_STAGE'], 409);
        }

        $user = auth()->user();

        $req->last_reminder_at = Carbon::now();
        $req->reminder_count += 1;
        $req->save();

        BorrowRequestEvent::record($req, 'reminder_sent', $user);

        // Send notification to student
        NotificationService::notifyBorrowRequestLifecycle($req, 'reminder_sent');

        return response()->json([
            'success' => true,
            'message' => 'Reminder sent successfully',
            'reminderCount' => $req->reminder_count
        ]);
    }

    public function inspectItems(Request $request, $id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isStaff(auth()->user(), $req)) {
            return $this->forbidden();
        }

        // Items are checked in once. A second submission would restock the
        // same units again and duplicate the replacement obligations.
        if (!in_array($req->status, BorrowRequest::OUT_STATUSES, true)) {
            return response()->json(['error' => 'This request has already been inspected.'], 409);
        }

        $validator = Validator::make($request->all(), [
            'items' => 'required|array',
            'items.*.itemId' => 'required|integer',
            'items.*.status' => 'required|in:good,damaged,missing',
            'items.*.notes' => 'nullable|string',
            'items.*.replacementQuantity' => 'nullable|integer|min:0',
            'items.*.dueDate' => 'nullable|date',
            'items.*.damagedQuantity' => 'nullable|integer|min:0',
            'items.*.missingQuantity' => 'nullable|integer|min:0',
            'items.*.additionalReturned' => 'nullable|integer|min:0',
            'items.*.remarks' => 'nullable|string|max:1000',
            'items.*.photos' => 'nullable|array|max:6',
            'items.*.photos.*' => 'string|url|max:2048',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid inputs', 'details' => $validator->errors()], 400);
        }

        $user = auth()->user();
        $obligationsCreated = 0;
        $hasIssues = false;

        try {
            DB::transaction(function () use (&$req, $request, $user, &$obligationsCreated, &$hasIssues) {
                // Locked and re-checked: two submissions at the same moment
                // must not restock the same units twice.
                $req = BorrowRequest::lockForUpdate()->find($req->id);
                if (!in_array($req->status, BorrowRequest::OUT_STATUSES, true)) {
                    throw new \DomainException('This request has already been inspected.');
                }

                $req->load(['student', 'instructor']);
                $studentName = $req->student ? ($req->student->first_name . ' ' . $req->student->last_name) : 'Unknown';
                $leaderName = $req->instructor ? ($req->instructor->first_name . ' ' . $req->instructor->last_name) : 'Unknown';
                $sessionDate = $req->borrow_date ? Carbon::parse($req->borrow_date)->format('Y-m-d') : 'Unknown';

                // Each check answers one line, so two lines of the same item
                // are each counted, and every line must be checked before the
                // request can close (otherwise its units would vanish).
                $lines = BorrowRequestItem::where('borrow_request_id', $req->id)->orderBy('id')->get();
                $used = [];
                $pairs = [];
                foreach ($request->items as $input) {
                    $line = $lines->first(fn ($l) => !isset($used[$l->id]) && (string) $l->item_id === (string) $input['itemId']);
                    if ($line) {
                        $used[$line->id] = true;
                        $pairs[] = [$line, $input];
                    }
                }
                $unchecked = $lines->filter(fn ($l) => $l->item_id && !isset($used[$l->id]));
                if ($unchecked->isNotEmpty()) {
                    throw new \InvalidArgumentException('Check every item before closing the return. Not checked yet: ' . $unchecked->pluck('name')->implode(', ') . '.');
                }

                foreach ($pairs as [$borrowItem, $inspectInput]) {
                    $quantity = (int) $borrowItem->quantity;

                    // Unit counts. Older clients send only a status and one affected
                    // quantity, which is then counted wholly under that status.
                    if (isset($inspectInput['damagedQuantity']) || isset($inspectInput['missingQuantity'])) {
                        $damaged = min($quantity, (int) ($inspectInput['damagedQuantity'] ?? 0));
                        $missing = min($quantity - $damaged, (int) ($inspectInput['missingQuantity'] ?? 0));
                    } else {
                        $affected = $inspectInput['status'] === 'good'
                            ? 0
                            : min($quantity, (int) ($inspectInput['replacementQuantity'] ?? $quantity));
                        $damaged = $inspectInput['status'] === 'damaged' ? $affected : 0;
                        $missing = $inspectInput['status'] === 'missing' ? $affected : 0;
                    }
                    $good = $quantity - $damaged - $missing;
                    $over = (int) ($inspectInput['additionalReturned'] ?? 0);
                    $status = $missing > 0 ? 'missing' : ($damaged > 0 ? 'damaged' : 'good');

                    $remarks = $inspectInput['notes'] ?? '';
                    $formattedNotes = null;
                    if ($status !== 'good') {
                        $formattedNotes = "Student: {$studentName} | Leader/Instructor: {$leaderName} | Lab Session Date: {$sessionDate} | Remarks: " . ($remarks ?: 'No remarks provided');
                    }

                    $dueDate = isset($inspectInput['dueDate']) ? Carbon::parse($inspectInput['dueDate']) : null;

                    $borrowItem->inspection_status = $status;
                    $borrowItem->inspection_date = Carbon::now();
                    $borrowItem->inspected_by = $user->id;
                    $borrowItem->inspection_notes = $formattedNotes ?: ($remarks ?: null);
                    $borrowItem->replacement_quantity = ($damaged + $missing) ?: null;
                    $borrowItem->due_date = $dueDate;

                    if (self::hasInspectionDetail()) {
                        $borrowItem->good_quantity = $good;
                        $borrowItem->damaged_quantity = $damaged;
                        $borrowItem->missing_quantity = $missing;
                        $borrowItem->over_returned_quantity = $over;
                        $borrowItem->inspection_remarks = $inspectInput['remarks'] ?? null;
                        $borrowItem->inspection_photos = array_values($inspectInput['photos'] ?? []);
                    }
                    $borrowItem->save();

                    // Every unit that physically came back in usable condition goes
                    // back on the shelf, including the good part of a line that also
                    // had damage, and any extra units handed in.
                    $restock = $good + $over;
                    if ($restock > 0 && InventoryItem::withTrashed()->whereKey($borrowItem->item_id)->exists()) {
                        StockLedger::move((int) $borrowItem->item_id, $restock, 'return', [
                            'reason' => $over > 0 ? "Returned in good condition ({$over} extra handed in)" : 'Returned in good condition',
                            'sourceType' => 'borrow_request',
                            'sourceId' => $req->id,
                            'sourceLabel' => 'REQ-' . strtoupper(substr((string) $req->id, -6)),
                            'user' => $user,
                        ]);
                    }

                    // One obligation per kind of loss, so a line with both damaged and
                    // missing units reports each under its own name.
                    foreach (['damaged' => $damaged, 'missing' => $missing] as $type => $units) {
                        if ($units <= 0) {
                            continue;
                        }

                        $hasIssues = true;

                        ReplacementCases::open([
                            'borrow_request_id' => $req->id,
                            'student_id' => $req->student_id,
                            'item_id' => $borrowItem->item_id,
                            'item_name' => $borrowItem->name,
                            'item_category' => $borrowItem->category,
                            'quantity' => $units,
                            'type' => $type,
                            'status' => 'pending',
                            'amount' => $units,
                            'amount_paid' => 0,
                            'resolution_type' => 'replacement',
                            'incident_date' => Carbon::now(),
                            'incident_notes' => $formattedNotes ?: 'Damaged or missing during return inspection.',
                            'due_date' => $dueDate ?? Carbon::now()->addDays(7),
                            'created_by' => $user->id,
                        ], $user);
                        $obligationsCreated++;
                    }
                }

                $req->status = $hasIssues ? 'missing' : 'returned';
                $req->returned_at = Carbon::now();
                $req->updated_by = $user->id;
                $req->save();
            });
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage(), 'code' => 'WRONG_STAGE'], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        BorrowRequestEvent::record($req, 'inspected', $user, null, [
            'outcome' => $hasIssues ? 'item_issue' : 'returned',
        ]);

        // Notify student
        if ($hasIssues) {
            NotificationService::notifyBorrowRequestLifecycle($req, 'item_issue');
        } else {
            NotificationService::notifyBorrowRequestLifecycle($req, 'returned');
        }

        return response()->json([
            'success' => true,
            'message' => 'Inspection saved successfully',
            'status' => $req->status,
            'obligationsCreated' => $obligationsCreated
        ]);
    }

    /**
     * PATCH /api/borrow-requests/{id}/due-date
     *
     * Move the replacement due date of a damaged or missing line. The line and
     * its open replacement obligations share the date, so both are updated.
     */
    public function updateReplacementDueDate(Request $request, $id)
    {
        $req = BorrowRequest::find($id);
        if (!$req) {
            return response()->json(['error' => 'Borrow request not found'], 404);
        }

        if (!$this->isStaff(auth()->user(), $req)) {
            return $this->forbidden();
        }

        $validator = Validator::make($request->all(), [
            'itemId' => 'required|integer',
            'dueDate' => 'required|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'A valid item and due date are required.'], 400);
        }

        $dueDate = Carbon::parse($request->dueDate)->endOfDay();

        $updated = BorrowRequestItem::where('borrow_request_id', $req->id)
            ->where('item_id', $request->itemId)
            ->whereIn('inspection_status', ['damaged', 'missing'])
            ->update(['due_date' => $dueDate]);

        if (!$updated) {
            return response()->json(['error' => 'That item has no replacement to reschedule.'], 404);
        }

        ReplacementObligation::where('borrow_request_id', $req->id)
            ->where('item_id', $request->itemId)
            ->where('status', 'pending')
            ->update(['due_date' => $dueDate, 'updated_by' => auth()->id(), 'updated_at' => Carbon::now()]);

        // Touch the request so open screens pick the change up.
        $req->touch();

        return response()->json($this->transformBorrowRequest($req->fresh($this->requestRelations())));
    }

    public function stream()
    {
        // Fingerprints are polled inside the stream and pushed the moment
        // they move; see StreamService for why the connection is short-lived.
        return StreamService::respond([
            'borrow_request_change' => [ChangeSignatures::class, 'borrowRequests'],
        ], auth()->user());
    }
}

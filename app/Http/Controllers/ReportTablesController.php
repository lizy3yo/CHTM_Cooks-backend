<?php

namespace App\Http\Controllers;

use App\Models\BorrowRequest;
use App\Models\BorrowRequestEvent;
use App\Models\ReplacementObligationEvent;
use App\Services\ReplacementCases;
use App\Models\ClassCode;
use App\Models\Donation;
use App\Models\DonationDeed;
use App\Models\ReplacementObligation;
use App\Models\User;
use App\Models\WalkInTransaction;
use App\Services\StudentIncidents;
use App\Services\StudentStatisticsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The table reports on the Reports page: the borrowing register, what is out
 * and overdue, damage and replacements, people, and donations. Each answers
 * "who did what, and when", one row per request, case, person or donation.
 *
 * Shares the period, filters and instructor scoping of the analytics report.
 */
class ReportTablesController extends AnalyticsReportController
{
    private const ROLES = ['instructor', 'custodian', 'superadmin', 'admin'];

    // ── Shared ────────────────────────────────────────────────────────────────

    /** Period, filters (scoped for instructors) and the signed-in user, or null when not allowed. */
    private function context(Request $request): ?array
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, self::ROLES, true)) {
            return null;
        }
        $period = $request->query('period', 'month');
        if (!in_array($period, ['week', 'month', 'semester'], true)) {
            $period = 'month';
        }
        $range = $this->getPeriodRange($period, $request->query('from'), $request->query('to'));

        $filters = [];
        foreach (['class_code_id', 'instructor_id', 'student_id', 'custodian_id'] as $key) {
            $v = $request->query($key);
            $list = array_values(array_filter(is_array($v) ? $v : [$v], fn ($x) => $x !== null && $x !== ''));
            $filters[$key] = $list ?: null;
        }

        return [
            'start' => $range['start'],
            'end' => $range['end'],
            'filters' => $this->scopeToInstructor($filters, $user),
            'user' => $user,
            'now' => Carbon::now(),
        ];
    }

    private function forbidden()
    {
        return response()->json(['error' => 'Forbidden'], 403);
    }

    private function failed(string $what, \Throwable $e)
    {
        Log::error("Failed to build {$what} report: " . $e->getMessage());
        return response()->json(['error' => "Failed to build the {$what} report"], 500);
    }

    private static function personName($user): ?string
    {
        if (!$user) return null;
        return trim("{$user->first_name} {$user->last_name}") ?: null;
    }

    private static function iso($date): ?string
    {
        return $date ? $date->toIso8601String() : null;
    }

    private static function classLabel($class): ?string
    {
        if (!$class) return null;
        return trim("{$class->course_code} - {$class->section}", ' -') ?: $class->code;
    }

    /** Whole days between two moments, rounded up (a few hours late is 1 day). */
    private static function daysBetween(Carbon $from, Carbon $to): int
    {
        return (int) max(1, ceil($from->diffInHours($to, true) / 24));
    }

    /** Requests matching the filters, created in the period. */
    private function periodRequests(array $ctx): Collection
    {
        return $this->applyRequestFilters(
            BorrowRequest::with(['items', 'student', 'classCode', 'instructor', 'custodian', 'events'])
                ->whereBetween('created_at', [$ctx['start'], $ctx['end']]),
            $ctx['filters']
        )->get();
    }

    /**
     * Desk walk-ins matching the filters. Walk-ins have no class or instructor:
     * a class filter matches the walk-ins of students in that class, and an
     * instructor filter matches none. A custodian filter matches who recorded it.
     */
    private function walkInQuery(array $filters)
    {
        $q = WalkInTransaction::with(['items', 'creator']);
        if (!empty($filters['instructor_id'])) {
            return $q->whereRaw('1 = 0');
        }
        if (!empty($filters['student_id'])) {
            $q->whereIn('student_id', $filters['student_id']);
        }
        if (!empty($filters['class_code_id'])) {
            $q->whereIn('student_id', StudentIncidents::studentIdsForClasses($filters['class_code_id']) ?: [0]);
        }
        if (!empty($filters['custodian_id'])) {
            $q->whereIn('created_by', $filters['custodian_id']);
        }
        return $q;
    }

    /** Student ids the filters narrow to, or null for everyone. */
    private function filteredStudentIds(array $filters): ?array
    {
        $sets = [];
        if (!empty($filters['student_id'])) {
            $sets[] = array_map('intval', $filters['student_id']);
        }
        if (!empty($filters['class_code_id'])) {
            $sets[] = StudentIncidents::studentIdsForClasses($filters['class_code_id']);
        }
        if (!empty($filters['instructor_id'])) {
            $ids = [];
            foreach ($filters['instructor_id'] as $id) {
                $ids = array_merge($ids, StudentIncidents::studentIdsForInstructor((int) $id));
            }
            $sets[] = $ids;
        }
        if (!$sets) return null;
        return array_values(array_intersect(...array_map(fn ($s) => array_values(array_unique($s)), $sets)));
    }

    /** A user's profile photo (cached for the request). */
    private static function photoOf($userId): ?string
    {
        static $photos = [];
        if (!$userId) return null;
        if (!array_key_exists((string) $userId, $photos)) {
            $photos[(string) $userId] = User::find($userId)?->profile_photo_url;
        }
        return $photos[(string) $userId];
    }

    /** The current photo of a piece of equipment. */
    private static function itemPicture($itemId): ?string
    {
        static $pictures = null;
        $pictures ??= \App\Models\InventoryItem::withTrashed()->pluck('picture', 'id');
        return $itemId ? ($pictures[$itemId] ?? null) : null;
    }

    /** The last time each step happened on a request, with who did it. */
    private function steps(BorrowRequest $r): array
    {
        $last = [];
        foreach ($r->events as $e) {
            $last[$e->event] = ['name' => $e->actor_name ?: null, 'at' => self::iso($e->occurred_at), 'id' => $e->actor_id ? (string) $e->actor_id : null];
        }
        // Older steps were logged without a name: fall back to the person on the request.
        $step = function (string $event, $user, $at) use ($last) {
            if (isset($last[$event])) {
                $id = $last[$event]['id'] ?? ($user?->id ? (string) $user->id : null);
                return ['name' => $last[$event]['name'] ?? self::personName($user), 'at' => $last[$event]['at'] ?? self::iso($at), 'id' => $id, 'photo' => self::photoOf($id)];
            }
            return $at ? ['name' => self::personName($user), 'at' => self::iso($at), 'id' => $user?->id ? (string) $user->id : null, 'photo' => $user?->profile_photo_url] : null;
        };

        return [
            'approved' => $step('approved', $r->instructor, $r->approved_at),
            'declined' => $step('rejected', $r->instructor, $r->rejected_at),
            'prepared' => $step('ready_for_pickup', $r->custodian, $r->released_at),
            'handedOver' => $step('picked_up', $r->custodian, $r->picked_up_at),
            'checked' => $step('inspected', $r->custodian, $r->returned_at),
            'cancelled' => $last['cancelled'] ?? null,
        ];
    }

    private function requestItems(BorrowRequest $r): array
    {
        return $r->items->map(fn ($i) => [
            'itemId' => $i->item_id ? (string) $i->item_id : null,
            'name' => $i->name,
            'picture' => self::itemPicture($i->item_id) ?? $i->picture,
            'quantity' => (int) $i->quantity,
            'damaged' => (int) ($i->damaged_quantity ?? ($i->inspection_status === 'damaged' ? $i->quantity : 0)),
            'missing' => (int) ($i->missing_quantity ?? ($i->inspection_status === 'missing' ? $i->quantity : 0)),
        ])->values()->all();
    }

    private function walkInItems(WalkInTransaction $w): array
    {
        return $w->items->map(fn ($i) => [
            'itemId' => $i->item_id ? (string) $i->item_id : null,
            'name' => $i->name,
            'picture' => self::itemPicture($i->item_id),
            'quantity' => (int) $i->quantity,
            'damaged' => $i->inspection_status === 'damaged' ? (int) ($i->replacement_quantity ?? $i->quantity) : 0,
            'missing' => $i->inspection_status === 'missing' ? (int) ($i->replacement_quantity ?? $i->quantity) : 0,
        ])->values()->all();
    }

    /** One register row for a borrow request. */
    private function requestRow(BorrowRequest $r, Carbon $now): array
    {
        $out = in_array($r->status, BorrowRequest::OUT_STATUSES, true);
        $overdue = $out && $r->return_date && $r->return_date->lt($now);
        $late = null;
        if ($r->returned_at && $r->return_date && $r->returned_at->gt($r->return_date)) {
            $late = self::daysBetween($r->return_date, $r->returned_at);
        } elseif ($overdue) {
            $late = self::daysBetween($r->return_date, $now);
        }

        return [
            'kind' => 'request',
            'id' => (string) $r->id,
            'reference' => 'REQ-' . strtoupper(substr((string) $r->id, -6)),
            'requestedAt' => self::iso($r->created_at),
            'status' => $overdue ? 'overdue' : $r->status,
            'borrower' => [
                'id' => $r->student_id ? (string) $r->student_id : null,
                'name' => self::personName($r->student) ?? 'Unknown student',
                'number' => $r->student?->student_number,
                'class' => self::classLabel($r->classCode),
                'photo' => $r->student?->profile_photo_url,
            ],
            'items' => $this->requestItems($r),
            'purpose' => $r->purpose,
            'steps' => $this->steps($r),
            'dueAt' => self::iso($r->return_date),
            'returnedAt' => self::iso($r->returned_at),
            'daysLate' => $late,
            'rejectReason' => $r->reject_reason,
        ];
    }

    /** One register row for a desk walk-in. */
    private function walkInRow(WalkInTransaction $w, Carbon $now): array
    {
        $overdue = $w->status === 'borrowed' && $w->return_date && $w->return_date->lt($now);
        $late = null;
        if ($w->returned_at && $w->return_date && $w->returned_at->gt($w->return_date)) {
            $late = self::daysBetween($w->return_date, $w->returned_at);
        } elseif ($overdue) {
            $late = self::daysBetween($w->return_date, $now);
        }
        $desk = self::personName($w->creator);

        return [
            'kind' => 'walk_in',
            'id' => (string) $w->id,
            'reference' => $w->reference,
            'requestedAt' => self::iso($w->borrow_date ?? $w->created_at),
            'status' => $overdue ? 'overdue' : $w->status,
            'borrower' => [
                'id' => $w->student_id ? (string) $w->student_id : null,
                'name' => $w->student_name ?: 'Walk-in borrower',
                'number' => $w->student_identifier,
                'class' => $w->class_code,
                'photo' => self::photoOf($w->student_id),
            ],
            'items' => $this->walkInItems($w),
            'purpose' => $w->purpose,
            'steps' => [
                'approved' => null,
                'declined' => null,
                'prepared' => null,
                'handedOver' => ['name' => $desk, 'at' => self::iso($w->borrow_date ?? $w->created_at), 'id' => $w->created_by ? (string) $w->created_by : null, 'photo' => $w->creator?->profile_photo_url],
                'checked' => $w->returned_at ? ['name' => null, 'at' => self::iso($w->returned_at)] : null,
                'cancelled' => null,
            ],
            'dueAt' => self::iso($w->return_date),
            'returnedAt' => self::iso($w->returned_at),
            'daysLate' => $late,
            'rejectReason' => null,
        ];
    }

    private static function rowText(array $row): string
    {
        $b = $row['borrower'];
        $parts = [$row['reference'], $b['name'], $b['number'], $b['class'], $row['purpose']];
        foreach (['approved', 'handedOver', 'checked'] as $s) {
            $parts[] = $row['steps'][$s]['name'] ?? '';
        }
        foreach ($row['items'] as $i) {
            $parts[] = $i['name'];
        }
        return mb_strtolower(implode(' ', array_filter($parts)));
    }

    /** Requests and walk-ins out past their return date, matching the filters (any period). */
    private function overdueNow(array $filters, Carbon $now): int
    {
        return $this->applyRequestFilters(BorrowRequest::overdue($now), $filters)->count()
            + $this->walkInQuery($filters)->where('status', 'borrowed')->where('return_date', '<', $now)->count();
    }

    private function page(Request $request, Collection $rows, int $default = 25): array
    {
        $perPage = max(5, min(200, (int) $request->query('per_page', $default)));
        $total = $rows->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($pages, (int) $request->query('page', 1)));
        return [
            'rows' => $rows->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'pages' => $pages,
        ];
    }

    // ── GET /api/reports/register ─────────────────────────────────────────────

    /**
     * Every request and desk walk-in in the period: who borrowed what, who
     * approved it, who handed it over, when it was due and who checked it back.
     */
    public function register(Request $request)
    {
        $ctx = $this->context($request);
        if (!$ctx) return $this->forbidden();

        try {
            $now = $ctx['now'];
            $requests = $this->periodRequests($ctx);
            $walkIns = $this->walkInQuery($ctx['filters'])
                ->whereBetween('borrow_date', [$ctx['start'], $ctx['end']])->get();

            // A clicked Overview chart bar or cell: the requests made on those
            // days, or on that weekday at that hour, in Philippine time. Counted
            // the way the analytics charts count (buildRequestsOverTime, buildPeakHeatmap).
            $dayFrom = $request->query('day_from');
            $dayTo = $request->query('day_to', $dayFrom);
            $dow = $request->query('dow');
            $hour = $request->query('hour');
            $inSlice = function ($r) use ($dayFrom, $dayTo, $dow, $hour) {
                $at = $r->created_at->copy()->setTimezone(AnalyticsReportController::LOCAL_TIMEZONE);
                $day = $at->format('Y-m-d');
                if ($dayFrom && ($day < $dayFrom || $day > $dayTo)) return false;
                if ($dow !== null && $dow !== '' && $at->dayOfWeek + 1 !== (int) $dow) return false;
                if ($hour !== null && $hour !== '' && $at->hour !== (int) $hour) return false;
                return true;
            };
            $sliced = $dayFrom || ($dow !== null && $dow !== '');

            $all = $requests->map(fn ($r) => $this->requestRow($r, $now))
                ->concat($walkIns->map(fn ($w) => $this->walkInRow($w, $now)));

            $handedOver = $requests->filter(fn ($r) => $r->picked_up_at || in_array($r->status, ['borrowed', 'pending_return', 'returned', 'missing', 'resolved'], true));
            $returned = $requests->filter(fn ($r) => $r->returned_at && $r->return_date);
            $onTime = $returned->filter(fn ($r) => $r->returned_at->lte($r->return_date))->count();
            $summary = [
                'requests' => $requests->count(),
                'walkIns' => $walkIns->count(),
                'unitsBorrowed' => (int) ($handedOver->sum(fn ($r) => $r->items->sum('quantity')) + $walkIns->sum(fn ($w) => $w->items->sum('quantity'))),
                'returned' => $returned->count(),
                'returnedOnTime' => $onTime,
                'onTimeRate' => $returned->count() ? (int) round($onTime / $returned->count() * 100) : null,
                'overdueNow' => $this->overdueNow($ctx['filters'], $now),
                'missingUnits' => (int) $all->sum(fn ($row) => array_sum(array_column($row['items'], 'missing'))),
            ];

            if ($sliced) {
                $keep = $requests->filter($inSlice)->map(fn ($r) => (string) $r->id)->flip();
                $all = $all->filter(fn ($row) => $row['kind'] === 'request' && isset($keep[$row['id']]));
            }

            $statusCounts = $all->countBy('status')->all();

            $kind = $request->query('kind', 'all');
            if (in_array($kind, ['request', 'walk_in'], true)) {
                $all = $all->where('kind', $kind);
            }
            $status = $request->query('status', 'all');
            if ($status && $status !== 'all') {
                $all = $all->where('status', $status);
            }
            // A clicked summary card shows the rows behind its number.
            $handedOverIds = $handedOver->map(fn ($r) => (string) $r->id)->flip();
            $all = match ($request->query('focus')) {
                'borrowed' => $all->filter(fn ($row) => $row['kind'] === 'walk_in' || isset($handedOverIds[$row['id']])),
                'returned' => $all->filter(fn ($row) => $row['kind'] === 'request' && $row['returnedAt'] && $row['dueAt']),
                'missing' => $all->filter(fn ($row) => array_sum(array_column($row['items'], 'missing')) > 0),
                default => $all,
            };
            $search = mb_strtolower(trim((string) $request->query('search', '')));
            if ($search !== '') {
                $all = $all->filter(fn ($row) => str_contains(self::rowText($row), $search));
            }

            $sort = $request->query('sort', 'newest');
            $all = match ($sort) {
                'oldest' => $all->sortBy('requestedAt'),
                'borrower' => $all->sortBy(fn ($r) => mb_strtolower($r['borrower']['name'])),
                'due' => $all->sortBy(fn ($r) => $r['dueAt'] ?? '9999'),
                default => $all->sortByDesc('requestedAt'),
            };

            return response()->json(['summary' => $summary, 'statusCounts' => $statusCounts] + $this->page($request, $all->values()));
        } catch (\Throwable $e) {
            return $this->failed('borrowing register', $e);
        }
    }

    // ── GET /api/reports/outstanding ──────────────────────────────────────────

    /**
     * Who has equipment right now (any period, overdue first), and every late
     * or never-returned borrowing due in the period, with its replacement status.
     */
    public function outstanding(Request $request)
    {
        $ctx = $this->context($request);
        if (!$ctx) return $this->forbidden();

        try {
            $now = $ctx['now'];
            $filters = $ctx['filters'];
            $with = ['items', 'student', 'classCode', 'instructor', 'custodian', 'events'];

            $outRequests = $this->applyRequestFilters(BorrowRequest::with($with)->whereIn('status', BorrowRequest::OUT_STATUSES), $filters)->get();
            $outWalkIns = $this->walkInQuery($filters)->where('status', 'borrowed')->get();
            $out = $outRequests->map(fn ($r) => $this->requestRow($r, $now))
                ->concat($outWalkIns->map(fn ($w) => $this->walkInRow($w, $now)))
                ->sortBy(fn ($r) => $r['dueAt'] ?? '9999')->values();

            // Due in the period and late: returned after the due date, still out past it, or missing.
            $dueRequests = $this->applyRequestFilters(BorrowRequest::with($with)->whereBetween('return_date', [$ctx['start'], $ctx['end']]), $filters)->get()
                ->filter(function ($r) use ($now) {
                    if ($r->status === 'missing') return true;
                    if ($r->returned_at) return $r->returned_at->gt($r->return_date);
                    return in_array($r->status, BorrowRequest::OUT_STATUSES, true) && $r->return_date->lt($now);
                });
            $dueWalkIns = $this->walkInQuery($filters)->whereBetween('return_date', [$ctx['start'], $ctx['end']])->get()
                ->filter(function ($w) use ($now) {
                    if ($w->status === 'missing') return true;
                    if ($w->returned_at) return $w->returned_at->gt($w->return_date);
                    return $w->status === 'borrowed' && $w->return_date->lt($now);
                });

            $obligations = ReplacementObligation::whereIn('borrow_request_id', $dueRequests->pluck('id'))->get()->groupBy('borrow_request_id');
            $late = $dueRequests->map(function ($r) use ($now, $obligations) {
                $row = $this->requestRow($r, $now);
                $cases = $obligations->get($r->id, collect());
                $row['replacement'] = $cases->isEmpty() ? null : ($cases->every(fn ($o) => $o->status === 'replaced') ? 'replaced' : 'pending');
                return $row;
            })->concat($dueWalkIns->map(fn ($w) => $this->walkInRow($w, $now) + ['replacement' => null]))
                ->sortByDesc(fn ($r) => $r['daysLate'] ?? 0)->values();

            // Any date: requests whose replacement pieces are still owed.
            $openCases = $this->applyRequestFilters(
                BorrowRequest::with($with)->whereIn('id', ReplacementObligation::where('status', '!=', 'replaced')->select('borrow_request_id')),
                $filters
            )->get()->map(fn ($r) => $this->requestRow($r, $now) + ['replacement' => 'pending'])
                ->sortByDesc(fn ($r) => $r['returnedAt'] ?? $r['dueAt'] ?? '')->values();

            $notReturned = $late->filter(fn ($r) => !$r['returnedAt'])->count();
            $summary = [
                'out' => $out->count(),
                'unitsOut' => (int) $out->sum(fn ($r) => array_sum(array_column($r['items'], 'quantity'))),
                'overdue' => $out->where('status', 'overdue')->count(),
                'dueToday' => $out->filter(fn ($r) => $r['dueAt'] && Carbon::parse($r['dueAt'])->isSameDay($now) && $r['status'] !== 'overdue')->count(),
                'lateReturns' => $late->count() - $notReturned,
                'notReturned' => $notReturned,
                'missingUnits' => (int) $late->sum(fn ($r) => array_sum(array_column($r['items'], 'missing'))),
                'openReplacements' => $openCases->count(),
            ];

            return response()->json(['summary' => $summary, 'out' => $out->all(), 'late' => $late->all(), 'openCases' => $openCases->all()]);
        } catch (\Throwable $e) {
            return $this->failed('out and overdue', $e);
        }
    }

    // ── GET /api/reports/damage ───────────────────────────────────────────────

    /** Every damaged or lost case in the period and how it was settled. */
    public function damage(Request $request)
    {
        $ctx = $this->context($request);
        if (!$ctx) return $this->forbidden();

        try {
            $cases = StudentIncidents::collect([
                'from' => $ctx['start'],
                'to' => $ctx['end'],
                'studentIds' => $this->filteredStudentIds($ctx['filters']),
            ]);
            $students = User::whereIn('id', $cases->pluck('studentId')->filter()->unique())->get()->keyBy('id');
            $classes = BorrowRequest::with(['classCode', 'instructor'])->whereIn('id', $cases->pluck('requestId')->filter()->unique())->get()->keyBy('id');

            $rows = $cases->map(function ($c) use ($students, $classes) {
                $s = $students->get((int) $c['studentId']);
                return [
                    'id' => $c['id'],
                    'source' => $c['source'],
                    'reference' => $c['reference'],
                    'requestId' => $c['requestId'],
                    'student' => [
                        'id' => $c['studentId'],
                        'name' => self::personName($s) ?? 'Unknown student',
                        'number' => $s?->student_number,
                        'photo' => $s?->profile_photo_url,
                        'class' => $c['requestId'] ? self::classLabel($classes->get((int) $c['requestId'])?->classCode) : null,
                    ],
                    'instructor' => $c['requestId'] ? self::personName($classes->get((int) $c['requestId'])?->instructor) : null,
                    'type' => $c['type'],
                    'itemId' => $c['itemId'] ?? null,
                    'itemName' => $c['itemName'],
                    'picture' => $c['picture'] ?? null,
                    'quantity' => $c['quantity'],
                    'outstanding' => $c['outstanding'],
                    'lost' => $c['lost'] ?? $c['quantity'],
                    'ratio' => $c['ratio'] ?? 1,
                    'received' => $c['received'] ?? 0,
                    'unitPrice' => $c['unitPrice'] ?? null,
                    'receivedValue' => isset($c['unitPrice']) ? round($c['unitPrice'] * ($c['received'] ?? 0), 2) : null,
                    'obligationId' => $c['obligationId'] ?? null,
                    'status' => $c['status'],
                    'incidentAt' => $c['incidentAt'],
                    'dueAt' => $c['dueDate'],
                    'resolvedAt' => $c['resolvedAt'],
                    'notes' => $c['notes'],
                ];
            })->sortBy(fn ($r) => [$r['status'] === 'pending' ? 0 : 1, -strtotime($r['incidentAt'] ?? '1970-01-01')])->values();

            $top = $rows->groupBy('itemName')->map(fn ($g, $name) => [
                'name' => $name,
                'cases' => $g->count(),
                'units' => (int) $g->sum('quantity'),
            ])->sortByDesc('units')->take(8)->values();

            $requests = $this->periodRequests($ctx);
            $walkIns = $this->walkInQuery($ctx['filters'])->whereBetween('borrow_date', [$ctx['start'], $ctx['end']])->get();
            $borrowedUnits = (int) ($requests->filter(fn ($r) => $r->picked_up_at)->sum(fn ($r) => $r->items->sum('quantity'))
                + $walkIns->sum(fn ($w) => $w->items->sum('quantity')));
            $damagedUnits = (int) $rows->where('type', 'damaged')->sum('lost');
            $missingUnits = (int) $rows->where('type', 'missing')->sum('lost');

            // Every ratio or price change in the period, naming who made it.
            $caseIds = $rows->pluck('obligationId')->filter()->values();
            $changes = !ReplacementCases::ready() || $caseIds->isEmpty() ? collect() : ReplacementObligationEvent::query()
                ->whereIn('obligation_id', $caseIds)
                ->whereIn('type', ['ratio', 'price'])
                ->orderByDesc('created_at')->orderByDesc('id')
                ->get()
                ->map(function ($e) use ($rows) {
                    $row = $rows->firstWhere('obligationId', (string) $e->obligation_id);
                    return [
                        'id' => (string) $e->id,
                        'at' => $e->created_at?->toIso8601String(),
                        'type' => $e->type,
                        'actorName' => $e->actor_name,
                        'actorRole' => $e->actor_role,
                        'oldValue' => $e->old_value,
                        'newValue' => $e->new_value,
                        'note' => $e->note,
                        'caseId' => $row['id'] ?? null,
                        'reference' => $row['reference'] ?? null,
                        'studentName' => $row['student']['name'] ?? null,
                        'itemName' => $row['itemName'] ?? null,
                    ];
                })->values();
            $receivedValue = (float) $rows->sum(fn ($r) => (float) ($r['receivedValue'] ?? 0));

            return response()->json([
                'summary' => [
                    'damaged' => $rows->where('type', 'damaged')->count(),
                    'missing' => $rows->where('type', 'missing')->count(),
                    'open' => $rows->where('status', 'pending')->count(),
                    'replaced' => $rows->where('status', 'replaced')->count(),
                    'unitsOwed' => (int) $rows->sum(fn ($r) => (int) ($r['outstanding'] ?? 0)),
                    'borrowedUnits' => $borrowedUnits,
                    'damagedUnits' => $damagedUnits,
                    'missingUnits' => $missingUnits,
                    'damageRate' => $borrowedUnits ? round(($damagedUnits + $missingUnits) / $borrowedUnits * 100, 1) : 0,
                    'receivedUnits' => (int) $rows->sum(fn ($r) => (int) ($r['received'] ?? 0)),
                    'receivedValue' => round($receivedValue, 2),
                    'changes' => $changes->count(),
                ],
                'changes' => $changes->all(),
                'cases' => $rows->all(),
                'topItems' => $top->all(),
            ]);
        } catch (\Throwable $e) {
            return $this->failed('damage and replacements', $e);
        }
    }

    // ── GET /api/reports/people?view=students|classes|instructors|staff ──────

    public function people(Request $request)
    {
        $ctx = $this->context($request);
        if (!$ctx) return $this->forbidden();

        $view = $request->query('view', 'students');
        // Instructors see their own students and classes, not staff or other instructors.
        if ($ctx['user']->role === 'instructor' && !in_array($view, ['students', 'classes'], true)) {
            return $this->forbidden();
        }

        try {
            $data = match ($view) {
                'classes' => $this->classesView($ctx),
                'instructors' => $this->instructorsView($ctx),
                'staff' => $this->staffView($ctx),
                default => $this->studentsView($ctx, $request),
            };
            $data['overview'] = $this->peopleOverview($ctx, $ctx['user']->role === 'instructor');
            return response()->json($data);
        } catch (\Throwable $e) {
            return $this->failed('people', $e);
        }
    }

    /** The numbers shown above every People view: who took part in the period. */
    private function peopleOverview(array $ctx, bool $isInstructor): array
    {
        $requests = $this->periodRequests($ctx);
        $walkInStudents = $this->walkInQuery($ctx['filters'])->whereBetween('borrow_date', [$ctx['start'], $ctx['end']])
            ->whereNotNull('student_id')->pluck('student_id');

        return [
            'students' => $requests->pluck('student_id')->filter()->concat($walkInStudents)->map(fn ($id) => (string) $id)->unique()->count(),
            'classes' => $requests->pluck('class_code_id')->filter()->unique()->count(),
            'instructorsApproved' => $requests->filter(fn ($r) => $r->approved_at && $r->instructor_id)->pluck('instructor_id')->unique()->count(),
            'staffActive' => $isInstructor ? null : $this->staffView($ctx)['summary']['staff'],
        ];
    }

    private function studentsView(array $ctx, Request $request): array
    {
        $now = $ctx['now'];
        $requests = $this->periodRequests($ctx)->filter(fn ($r) => $r->student_id);
        $walkIns = $this->walkInQuery($ctx['filters'])->whereBetween('borrow_date', [$ctx['start'], $ctx['end']])
            ->whereNotNull('student_id')->get();
        $incidents = StudentIncidents::collect([
            'from' => $ctx['start'],
            'to' => $ctx['end'],
            'studentIds' => $this->filteredStudentIds($ctx['filters']),
        ])->groupBy('studentId');

        $ids = $requests->pluck('student_id')->concat($walkIns->pluck('student_id'))->unique()->values();
        $users = User::whereIn('id', $ids)->get()->keyBy('id');

        $rows = $ids->map(function ($id) use ($requests, $walkIns, $incidents, $users, $now) {
            $mine = $requests->where('student_id', $id);
            $desk = $walkIns->where('student_id', $id);
            $latest = $mine->sortByDesc('created_at')->first();
            $late = $mine->filter(fn ($r) => $r->returned_at && $r->return_date && $r->returned_at->gt($r->return_date))->count()
                + $desk->filter(fn ($w) => $w->returned_at && $w->return_date && $w->returned_at->gt($w->return_date))->count();
            $notReturned = $mine->filter(fn ($r) => in_array($r->status, BorrowRequest::OUT_STATUSES, true) && $r->return_date && $r->return_date->lt($now))->count()
                + $desk->filter(fn ($w) => $w->status === 'borrowed' && $w->return_date && $w->return_date->lt($now))->count();
            $cases = $incidents->get((string) $id, collect());
            $u = $users->get($id);
            return [
                'id' => (string) $id,
                'name' => self::personName($u) ?? 'Unknown student',
                'number' => $u?->student_number,
                'photo' => $u?->profile_photo_url,
                'class' => $latest ? self::classLabel($latest->classCode) : null,
                'timesBorrowed' => $mine->count() + $desk->count(),
                'units' => (int) ($mine->sum(fn ($r) => $r->items->sum('quantity')) + $desk->sum(fn ($w) => $w->items->sum('quantity'))),
                'lateReturns' => $late,
                'notReturned' => $notReturned,
                'damagedOrLost' => $cases->count(),
                'owed' => (int) $cases->sum(fn ($c) => (int) ($c['outstanding'] ?? 0)),
                'lastBorrowedAt' => self::iso($latest?->created_at),
            ];
        });

        $search = mb_strtolower(trim((string) $request->query('search', '')));
        if ($search !== '') {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower("{$r['name']} {$r['number']} {$r['class']}"), $search));
        }
        // Students with problems first, then the most active.
        $rows = $rows->sortBy(fn ($r) => [-($r['notReturned'] * 100 + $r['damagedOrLost'] * 10 + $r['lateReturns']), -$r['timesBorrowed'], $r['name']])->values();

        $paged = $this->page($request, $rows);
        // Trust scores only for the rows on screen: each is a full statistics pass.
        foreach ($paged['rows'] as &$row) {
            $stats = StudentStatisticsService::computeStudentStatistics((int) $row['id'], '180d');
            $row['trustScore'] = $stats['trustScore']['score'] ?? null;
            $row['trustLabel'] = $stats['trustScore']['tierLabel'] ?? null;
            $row['trustTier'] = $stats['trustScore']['tier'] ?? null;
        }
        unset($row);

        return [
            'view' => 'students',
            'summary' => [
                'students' => $ids->count(),
                'withLate' => $rows->where('lateReturns', '>', 0)->count(),
                'withNotReturned' => $rows->where('notReturned', '>', 0)->count(),
                'withDamage' => $rows->where('damagedOrLost', '>', 0)->count(),
            ],
        ] + $paged;
    }

    private function classesView(array $ctx): array
    {
        $requests = $this->periodRequests($ctx);
        $rows = $this->buildGroupBreakdown($requests, 'class', $ctx['now']);
        $teachers = ClassCode::with('instructors')->whereIn('id', array_filter(array_column($rows, 'id')))->get()
            ->mapWithKeys(fn ($c) => [(string) $c->id => $c->instructors->map(fn ($u) => self::personName($u))->filter()->implode(', ')]);
        $students = $requests->groupBy(fn ($r) => (string) ($r->class_code_id ?: 0))->map(fn ($g) => $g->pluck('student_id')->unique()->count());
        foreach ($rows as &$row) {
            $row['instructors'] = $teachers[$row['id']] ?? null;
            $row['students'] = $students[$row['id']] ?? 0;
        }
        unset($row);

        return [
            'view' => 'classes',
            'summary' => [
                'classes' => count(array_filter($rows, fn ($r) => $r['id'] !== '0')),
                'requests' => $requests->count(),
                'late' => array_sum(array_column($rows, 'late')),
                'damaged' => array_sum(array_column($rows, 'damaged')) + array_sum(array_column($rows, 'missing')),
            ],
            'rows' => $rows,
            'total' => count($rows),
        ];
    }

    private function instructorsView(array $ctx): array
    {
        $requests = $this->periodRequests($ctx)->filter(fn ($r) => $r->instructor_id);
        $rows = $requests->groupBy('instructor_id')->map(function ($g) {
            $decided = $g->map(function ($r) {
                $at = $r->approved_at ?? $r->rejected_at;
                return $at && $at->gt($r->created_at) ? $r->created_at->diffInMinutes($at, true) / 60 : null;
            })->filter(fn ($h) => $h !== null);
            $first = $g->first();
            return [
                'id' => (string) $first->instructor_id,
                'name' => self::personName($first->instructor) ?? 'Unknown instructor',
                'photo' => $first->instructor?->profile_photo_url,
                'received' => $g->count(),
                'approved' => $g->filter(fn ($r) => $r->approved_at)->count(),
                'declined' => $g->filter(fn ($r) => $r->rejected_at || $r->status === 'rejected')->count(),
                'waiting' => $g->whereIn('status', ['pending_instructor', 'pending_appeal'])->count(),
                'avgHoursToDecide' => $decided->count() ? round($decided->avg(), 1) : null,
            ];
        })->sortByDesc('received')->values();

        return [
            'view' => 'instructors',
            'summary' => [
                'instructors' => $rows->count(),
                'approved' => (int) $rows->sum('approved'),
                'declined' => (int) $rows->sum('declined'),
                'waiting' => (int) $rows->sum('waiting'),
            ],
            'rows' => $rows->all(),
            'total' => $rows->count(),
        ];
    }

    private function staffView(array $ctx): array
    {
        $filters = $ctx['filters'];
        $hasRequestFilter = !empty($filters['class_code_id']) || !empty($filters['instructor_id']) || !empty($filters['student_id']);

        $events = BorrowRequestEvent::query()
            ->whereBetween('occurred_at', [$ctx['start'], $ctx['end']])
            ->whereIn('event', ['ready_for_pickup', 'picked_up', 'inspected'])
            ->whereNotNull('actor_id')
            ->when($hasRequestFilter, fn ($q) => $q->whereIn('borrow_request_id', $this->applyRequestFilters(BorrowRequest::query(), $filters)->select('id')))
            ->get(['actor_id', 'actor_name', 'actor_role', 'event']);

        $walkIns = $this->walkInQuery($filters)->whereBetween('borrow_date', [$ctx['start'], $ctx['end']])
            ->whereNotNull('created_by')->get(['created_by'])->countBy('created_by');
        $ledger = DB::table('stock_movements')->whereBetween('created_at', [$ctx['start'], $ctx['end']])
            ->whereNotNull('user_id')->groupBy('user_id')->select('user_id', DB::raw('count(*) as c'))->pluck('c', 'user_id');
        $edits = DB::table('inventory_history')->whereBetween('timestamp', [$ctx['start'], $ctx['end']])
            ->whereNotNull('user_id')->groupBy('user_id')->select('user_id', DB::raw('count(*) as c'))->pluck('c', 'user_id');

        $ids = $events->pluck('actor_id')->concat($walkIns->keys())->concat($ledger->keys())->concat($edits->keys())
            ->map(fn ($id) => (int) $id)->unique()->values();
        $users = User::whereIn('id', $ids)->whereIn('role', ['custodian', 'admin', 'superadmin'])->get()->keyBy('id');

        $rows = $users->map(function ($u) use ($events, $walkIns, $ledger, $edits) {
            $mine = $events->where('actor_id', $u->id);
            return [
                'id' => (string) $u->id,
                'name' => self::personName($u) ?? $u->email,
                'photo' => $u->profile_photo_url,
                'role' => $u->role,
                'prepared' => $mine->where('event', 'ready_for_pickup')->count(),
                'handedOver' => $mine->where('event', 'picked_up')->count(),
                'returnsChecked' => $mine->where('event', 'inspected')->count(),
                'walkIns' => (int) ($walkIns[$u->id] ?? 0),
                'equipmentChanges' => (int) ($ledger[$u->id] ?? 0) + (int) ($edits[$u->id] ?? 0),
            ];
        })->sortByDesc(fn ($r) => $r['handedOver'] + $r['returnsChecked'] + $r['walkIns'] + $r['equipmentChanges'])->values();

        return [
            'view' => 'staff',
            'summary' => [
                'staff' => $rows->count(),
                'handedOver' => (int) $rows->sum('handedOver'),
                'returnsChecked' => (int) $rows->sum('returnsChecked'),
                'walkIns' => (int) $rows->sum('walkIns'),
            ],
            'rows' => $rows->all(),
            'total' => $rows->count(),
        ];
    }

    // ── GET /api/reports/donations ────────────────────────────────────────────

    /** Donated equipment received in the period, and the deeds of donation. */
    public function donations(Request $request)
    {
        $ctx = $this->context($request);
        if (!$ctx) return $this->forbidden();

        try {
            $items = Donation::with(['deed'])->whereBetween('date', [$ctx['start'], $ctx['end']])
                ->orderByDesc('date')->orderByDesc('id')->get();
            $encoders = User::whereIn('id', $items->pluck('created_by')->filter()->unique())->get()->keyBy('id');

            $itemRows = $items->map(fn ($d) => [
                'id' => (string) $d->id,
                'receipt' => $d->receipt_number,
                'date' => self::iso($d->date),
                'donor' => $d->donor_name,
                'itemName' => $d->item_name,
                'itemId' => $d->inventory_item_id ? (string) $d->inventory_item_id : null,
                'picture' => self::itemPicture($d->inventory_item_id),
                'quantity' => (int) $d->quantity,
                'unit' => $d->unit,
                'unitValue' => $d->unit_cost !== null ? (float) $d->unit_cost : null,
                'total' => $d->unit_cost !== null ? round((float) $d->unit_cost * (int) $d->quantity, 2) : null,
                'addedTo' => $d->inventory_action === 'new_item' ? 'new' : 'existing',
                'deedStatus' => $d->deed_status,
                'deed' => $d->deed?->reference,
                'encodedBy' => self::personName($encoders->get($d->created_by)),
            ])->values();

            $deeds = DonationDeed::whereBetween('date_donated', [$ctx['start']->toDateString(), $ctx['end']->toDateString()])
                ->orderByDesc('date_donated')->orderByDesc('id')->get();
            $deedItems = Donation::whereIn('deed_id', $deeds->pluck('id'))->get()->groupBy('deed_id');
            $deedEncoders = User::whereIn('id', $deeds->pluck('encoded_by')->filter()->unique())->get()->keyBy('id');
            $deedRows = $deeds->map(function ($d) use ($deedItems, $deedEncoders) {
                $lines = $deedItems->get($d->id, collect());
                return [
                    'id' => (string) $d->id,
                    'reference' => $d->reference,
                    'date' => self::iso($d->date_donated),
                    'representative' => $d->representative_name,
                    'program' => $d->program,
                    'orNumber' => $d->or_number,
                    'items' => $lines->count(),
                    'units' => (int) $lines->sum('quantity'),
                    'declaredTotal' => $d->declared_total !== null ? (float) $d->declared_total : null,
                    'files' => count($d->files ?? []),
                    'signed' => $lines->isNotEmpty() && $lines->every(fn ($l) => $l->deed_status === 'signed'),
                    'encodedBy' => self::personName($deedEncoders->get($d->encoded_by)),
                ];
            })->values();

            return response()->json([
                'summary' => [
                    'donations' => $itemRows->count(),
                    'units' => (int) $itemRows->sum('quantity'),
                    'value' => round((float) $itemRows->sum(fn ($r) => (float) ($r['total'] ?? 0)), 2),
                    'donors' => $itemRows->pluck('donor')->filter()->unique()->count(),
                    'deeds' => $deedRows->count(),
                    'unsigned' => $itemRows->filter(fn ($r) => $r['deedStatus'] && $r['deedStatus'] !== 'signed')->count(),
                ],
                'items' => $itemRows->all(),
                'deeds' => $deedRows->all(),
            ]);
        } catch (\Throwable $e) {
            return $this->failed('donations', $e);
        }
    }
}

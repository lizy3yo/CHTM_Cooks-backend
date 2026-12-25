<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\ClassCode;
use App\Models\BorrowRequest;
use App\Models\BorrowRequestItem;
use App\Models\ReplacementObligation;
use App\Models\Donation;
use App\Models\InventoryItem;
use App\Models\InventoryActivityLog;
use App\Models\WalkInTransaction;
use App\Services\StudentStatisticsService;
use App\Services\StudentIncidents;
use Carbon\Carbon;
use DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Collection;

class AnalyticsReportController extends Controller
{
    /**
     * Times are stored in UTC; the lab works in Philippine time. The per-day
     * and busiest-hours charts count in this zone, so a request made at 9 AM
     * shows at 9 AM on the day it was made.
     */
    public const LOCAL_TIMEZONE = 'Asia/Manila';

    private ?\Illuminate\Support\Collection $itemPictures = null;

    /** Current photo of an inventory item, so report details can show it. */
    private function pictureOf($itemId): ?string
    {
        $this->itemPictures ??= InventoryItem::withTrashed()->pluck('picture', 'id');

        return $itemId ? ($this->itemPictures[$itemId] ?? null) : null;
    }

    /**
     * Borrow request status as shown in exports ("pending_return" → "Pending Return").
     * pending_instructor is shown as "Under Review", matching the app.
     */
    private static function statusLabel(string $status): string
    {
        if ($status === 'pending_instructor') {
            return 'Under Review';
        }
        return ucwords(str_replace('_', ' ', $status));
    }

    protected function getPeriodRange(string $period, ?string $from = null, ?string $to = null): array
    {
        $end = \App\Helpers\SafeDate::parse($to) ?? Carbon::now();
        $end->endOfDay();

        if ($fromDate = \App\Helpers\SafeDate::parse($from)) {
            $start = $fromDate->startOfDay();
            return ['start' => $start, 'end' => $end, 'label' => $start->format('M j, Y') . ' - ' . $end->format('M j, Y')];
        }

        $start = $end->copy();
        if ($period === 'week') {
            $start->subDays(7)->startOfDay();
            $label = 'Last 7 Days';
        } elseif ($period === 'semester') {
            $start->subMonths(6)->startOfDay();
            $label = 'Last 6 Months';
        } else {
            // Month-to-date really starts on the 1st (it used to be the last 30 days).
            $start->startOfMonth();
            $label = 'Month-to-Date';
        }
        return ['start' => $start, 'end' => $end, 'label' => $label];
    }

    /**
     * Instructors see only their own classes: the class filter is limited to
     * the classes they teach (a class they don't teach matches nothing).
     */
    protected function scopeToInstructor(array $filters, $user): array
    {
        if (!$user || $user->role !== 'instructor') {
            return $filters;
        }
        $own = DB::table('class_code_instructor')->where('user_id', $user->id)->pluck('class_code_id')
            ->merge(BorrowRequest::where('instructor_id', $user->id)->whereNotNull('class_code_id')->distinct()->pluck('class_code_id'))
            ->map(fn ($id) => (string) $id)->unique()->values()->all();
        $asked = array_values(array_filter((array) ($filters['class_code_id'] ?? []), fn ($v) => $v !== null && $v !== ''));
        $allowed = $asked ? array_values(array_intersect(array_map('strval', $asked), $own)) : $own;
        $filters['class_code_id'] = $allowed ?: ['0'];
        // A student filter only names students of those classes.
        $students = array_values(array_filter((array) ($filters['student_id'] ?? []), fn ($v) => $v !== null && $v !== ''));
        if ($students) {
            $mine = DB::table('class_code_student')->whereIn('class_code_id', $own)->pluck('user_id')
                ->merge(BorrowRequest::whereIn('class_code_id', $own)->distinct()->pluck('student_id'))
                ->map(fn ($id) => (string) $id)->unique()->all();
            $filters['student_id'] = array_values(array_intersect(array_map('strval', $students), $mine)) ?: ['0'];
        }
        // Other instructors' and custodians' filters don't apply to their view.
        $filters['instructor_id'] = null;
        $filters['custodian_id'] = null;
        return $filters;
    }

    /** The class / instructor / student / custodian filters on a request query. */
    protected function applyRequestFilters($query, array $filters)
    {
        foreach (['class_code_id', 'instructor_id', 'student_id', 'custodian_id'] as $fk) {
            if (!empty($filters[$fk])) {
                $query->whereIn($fk, (array) $filters[$fk]);
            }
        }
        return $query;
    }

    private function getReportData(Carbon $start, Carbon $end, string $period, array $filters = []): array
    {
        $now = Carbon::now();

        // Normalize every filter to either null or a non-empty list, so a single
        // selection and a multi-selection are handled uniformly (via whereIn).
        $normalizeFilter = function ($v) {
            if ($v === null || $v === '') return null;
            $arr = is_array($v) ? $v : [$v];
            $arr = array_values(array_filter($arr, fn($x) => $x !== null && $x !== ''));
            return count($arr) ? $arr : null;
        };
        foreach (['class_code_id', 'instructor_id', 'student_id', 'custodian_id', 'walk_in_person'] as $fk) {
            $filters[$fk] = $normalizeFilter($filters[$fk] ?? null);
        }

        $query = BorrowRequest::with(['items', 'student', 'instructor', 'custodian'])
            ->whereBetween('created_at', [$start, $end]);

        if (!empty($filters['class_code_id'])) {
            $query->whereIn('class_code_id', $filters['class_code_id']);
        }
        if (!empty($filters['instructor_id'])) {
            $query->whereIn('instructor_id', $filters['instructor_id']);
        }
        if (!empty($filters['student_id'])) {
            $query->whereIn('student_id', $filters['student_id']);
        }
        if (!empty($filters['custodian_id'])) {
            $query->whereIn('custodian_id', $filters['custodian_id']);
        }

        $requests = $query->get();

        $borrowRequestsReport = $this->getBorrowRequestsReport($start, $end, $now, $requests, $filters);

        $filtersInfo = [];
        if (!empty($filters['class_code_id'])) {
            $names = ClassCode::whereIn('id', $filters['class_code_id'])->get()
                ->map(fn($cc) => "{$cc->course_code} - {$cc->section}")->all();
            if ($names) $filtersInfo[] = 'Class: ' . implode(', ', $names);
        }
        if (!empty($filters['instructor_id'])) {
            $names = User::whereIn('id', $filters['instructor_id'])->get()
                ->map(fn($u) => "{$u->first_name} {$u->last_name}")->all();
            if ($names) $filtersInfo[] = 'Instructor: ' . implode(', ', $names);
        }
        if (!empty($filters['student_id'])) {
            $names = User::whereIn('id', $filters['student_id'])->get()
                ->map(fn($u) => "{$u->first_name} {$u->last_name}")->all();
            if ($names) $filtersInfo[] = 'Student: ' . implode(', ', $names);
        }
        if (!empty($filters['custodian_id'])) {
            $names = User::whereIn('id', $filters['custodian_id'])->get()
                ->map(fn($u) => "{$u->first_name} {$u->last_name}")->all();
            if ($names) $filtersInfo[] = 'Custodian: ' . implode(', ', $names);
        }
        if (!empty($filters['walk_in_person'])) {
            $filtersInfo[] = 'Walk-in: ' . implode(', ', $filters['walk_in_person']);
        }
        $filtersLabel = count($filtersInfo) > 0 ? implode(', ', $filtersInfo) : 'None';

        return [
            'meta' => [
                'period' => $period,
                'from' => $start->toIso8601String(),
                'to' => $end->toIso8601String(),
                'generatedAt' => $now->toIso8601String(),
                'filtersLabel' => $filtersLabel
            ],
            'borrowRequests' => $borrowRequestsReport['data'],
            'lossAndDamage' => $this->getLossAndDamageReport($start, $end, $filters),
            'inventory' => $this->getInventoryReport($start, $end, $requests, $borrowRequestsReport['itemsBorrowed'], $filters),
            'replacement' => $this->getReplacementReport($filters),
            'studentRisk' => $this->getStudentRiskReport($start, $end, $now, $filters),
            'walkIns' => $this->getWalkInsReport($start, $end, $filters)
        ];
    }

    /**
     * Walk-in (alternative desk) transactions in the period. These are custodian-recorded
     * checkouts to walk-in borrowers — registered students or guests from anywhere.
     */
    private function getWalkInsReport(Carbon $start, Carbon $end, array $filters = []): array
    {
        $query = WalkInTransaction::with('items')
            ->whereBetween('borrow_date', [$start, $end]);

        // Walk-ins have no class of their own: a class filter matches the
        // walk-ins of students enrolled in those classes. Instructor and
        // custodian filters have no walk-in equivalent.
        if (!empty($filters['student_id'])) {
            $query->whereIn('student_id', $filters['student_id']);
        }
        if (!empty($filters['class_code_id'])) {
            $query->whereIn('student_id', \App\Services\StudentIncidents::studentIdsForClasses($filters['class_code_id']) ?: [0]);
        }
        // Scope to a single walk-in borrower (registered student OR guest) by name.
        if (!empty($filters['walk_in_person'])) {
            $query->whereIn('student_name', $filters['walk_in_person']);
        }

        $walkIns = $query->orderBy('borrow_date', 'desc')->get();

        $itemsOut = 0;
        foreach ($walkIns as $w) {
            if ($w->status === 'borrowed') {
                $itemsOut += $w->items->sum('quantity');
            }
        }

        $summary = [
            'total' => $walkIns->count(),
            'out' => $walkIns->where('status', 'borrowed')->count(),
            'returned' => $walkIns->where('status', 'returned')->count(),
            'issues' => $walkIns->where('status', 'missing')->count(),
            'itemsOut' => $itemsOut,
            'uniquePeople' => $walkIns->pluck('student_name')->unique()->count()
        ];

        $transactions = $walkIns->take(200)->map(function ($w) {
            return [
                'id' => $w->reference,
                'studentName' => $w->student_name,
                'studentId' => $w->student_identifier ?? '',
                'email' => $w->email ?? '',
                'classCode' => $w->class_code ?? '',
                'purpose' => $w->purpose ?? '',
                'usageLocation' => $w->usage_location,
                'borrowDate' => $w->borrow_date ? $w->borrow_date->toIso8601String() : null,
                'returnDate' => $w->return_date ? $w->return_date->toIso8601String() : null,
                'status' => $w->status,
                'returnedAt' => $w->returned_at ? $w->returned_at->toIso8601String() : null,
                'notes' => $w->notes,
                'items' => $w->items->map(fn($i) => [
                    'name' => $i->name,
                    'quantity' => (int) $i->quantity,
                    'category' => $i->category ?? '',
                    'picture' => $this->pictureOf($i->item_id),
                    'inspectionStatus' => $i->inspection_status,
                ])->values()->toArray()
            ];
        })->values()->toArray();

        return [
            'summary' => $summary,
            'transactions' => $transactions
        ];
    }

    private function getBorrowRequestsReport(Carbon $start, Carbon $end, Carbon $now, \Illuminate\Database\Eloquent\Collection $requests, array $filters = []): array
    {
        $itemsBorrowed = $this->buildItemsBorrowed($requests);

        return [
            'data' => [
                'requestsOverTime' => $this->buildRequestsOverTime($requests),
                'statusBreakdown' => $this->buildStatusBreakdown($requests),
                'turnaround' => $this->buildTurnaround($start, $end, $filters),
                'overdueCount' => $this->applyRequestFilters(BorrowRequest::overdue($now), $filters)->count(),
                'overdueRequests' => $this->buildOverdueRequests($now, $filters),
                'peakHeatmap' => $this->buildPeakHeatmap($requests),
                'borrowingAverages' => $this->buildBorrowingAverages($requests),
                'itemsBorrowed' => $itemsBorrowed,
                'itemEntries' => $this->buildItemEntries($requests),
                'borrowers' => $this->buildBorrowers($requests),
                'byClass' => $this->buildGroupBreakdown($requests, 'class', $now),
                'byInstructor' => $this->buildGroupBreakdown($requests, 'instructor', $now)
            ],
            'itemsBorrowed' => $itemsBorrowed
        ];
    }

    // The builders below each produce one section of the borrow-requests
    // report. They are separate so no single method grows past what static
    // analysis (Intelephense) can type-check.

    private function buildOverdueRequests(Carbon $now, array $filters = []): array
    {
        $overdueList = $this->applyRequestFilters(BorrowRequest::with(['student', 'items']), $filters)
            ->overdue($now)
            ->orderBy('return_date', 'asc')
            ->limit(20)
            ->get();

        return $overdueList->map(function ($r) use ($now) {
            return [
                '_id' => (string) $r->id,
                'studentName' => $r->student ? ($r->student->first_name . ' ' . $r->student->last_name) : 'Unknown Student',
                'returnDate' => $r->return_date ? $r->return_date->toIso8601String() : null,
                'daysOverdue' => $r->return_date ? round($now->diffInHours($r->return_date, true) / 24, 1) : 0,
                'itemCount' => $r->items->count()
            ];
        })->toArray();
    }

    /** Request counts grouped by date, for the chart. */
    private function buildRequestsOverTime(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $requestsOverTime = [];
        $timelineGroup = $requests->groupBy(fn($r) => $r->created_at->copy()->setTimezone(self::LOCAL_TIMEZONE)->format('Y-m-d'));
        foreach ($timelineGroup as $date => $group) {
            $requestsOverTime[] = [
                'date' => $date,
                'count' => $group->count()
            ];
        }
        usort($requestsOverTime, fn($a, $b) => strcmp($a['date'], $b['date']));

        return $requestsOverTime;
    }

    private function buildStatusBreakdown(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $statusBreakdown = [];
        $statusGroup = $requests->groupBy('status');
        foreach ($statusGroup as $status => $group) {
            $statusBreakdown[] = [
                'status' => $status,
                'count' => $group->count()
            ];
        }

        return $statusBreakdown;
    }

    /** Peak heatmap: day of week vs hour. */
    private function buildPeakHeatmap(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $peakHeatmap = [];
        $heatmapCounts = [];
        foreach ($requests as $r) {
            $at = $r->created_at->copy()->setTimezone(self::LOCAL_TIMEZONE);
            $day = $at->dayOfWeek + 1; // 1 = Sun, 7 = Sat
            $hour = $at->hour;
            $key = "{$day}-{$hour}";
            $heatmapCounts[$key] = ($heatmapCounts[$key] ?? 0) + 1;
        }
        foreach ($heatmapCounts as $key => $count) {
            list($day, $hour) = explode('-', $key);
            $peakHeatmap[] = [
                'dayOfWeek' => (int) $day,
                'hour' => (int) $hour,
                'count' => $count
            ];
        }

        return $peakHeatmap;
    }

    private function buildTurnaround(Carbon $start, Carbon $end, array $filters = []): array
    {
        $turnaroundRequests = $this->applyRequestFilters(BorrowRequest::query(), $filters)
            ->whereBetween('created_at', [$start, $end])
            ->whereNotNull('returned_at')
            ->get();
        $totalApprovalHours = 0; $approvalCount = 0;
        $totalReleaseHours = 0; $releaseCount = 0;
        $totalReturnHours = 0; $returnCount = 0;

        foreach ($turnaroundRequests as $r) {
            if ($r->approved_at && $r->created_at) {
                $totalApprovalHours += $r->approved_at->diffInHours($r->created_at, true);
                $approvalCount++;
            }
            // Both steps meet at the pickup itself, not at when it was made
            // ready: that is often the day before.
            if ($r->picked_up_at && $r->approved_at) {
                $totalReleaseHours += $r->picked_up_at->diffInHours($r->approved_at, true);
                $releaseCount++;
            }
            if ($r->returned_at && $r->picked_up_at) {
                $totalReturnHours += $r->returned_at->diffInHours($r->picked_up_at, true);
                $returnCount++;
            }
        }

        return [
            'avgApprovalHours' => $approvalCount > 0 ? round($totalApprovalHours / $approvalCount, 1) : 0,
            'avgReleaseHours' => $releaseCount > 0 ? round($totalReleaseHours / $releaseCount, 1) : 0,
            'avgReturnHours' => $returnCount > 0 ? round($totalReturnHours / $returnCount, 1) : 0
        ];
    }

    private function buildBorrowingAverages(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $totalRequests = $requests->count();
        $totalItemsCount = 0;
        $totalQuantityCount = 0;
        foreach ($requests as $r) {
            $totalItemsCount += $r->items->count();
            $totalQuantityCount += $r->items->sum('quantity');
        }

        return [
            'avgItemsPerRequest' => $totalRequests > 0 ? round($totalItemsCount / $totalRequests, 1) : 0,
            'avgQuantityPerRequest' => $totalRequests > 0 ? round($totalQuantityCount / $totalRequests, 1) : 0,
            'totalRequests' => $totalRequests
        ];
    }

    private function buildItemsBorrowed(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $itemsBorrowedMap = [];
        foreach ($requests as $r) {
            foreach ($r->items as $item) {
                $itemId = $item->item_id;
                if (!isset($itemsBorrowedMap[$itemId])) {
                    $itemsBorrowedMap[$itemId] = [
                        'id' => (string) $itemId,
                        'name' => $item->name,
                        'category' => $item->category,
                        'picture' => $this->pictureOf($itemId) ?? $item->picture,
                        'totalQuantity' => 0,
                        'borrowCount' => 0
                    ];
                }
                $itemsBorrowedMap[$itemId]['totalQuantity'] += $item->quantity;
                $itemsBorrowedMap[$itemId]['borrowCount'] += 1;
            }
        }
        $itemsBorrowed = array_values($itemsBorrowedMap);
        usort($itemsBorrowed, fn($a, $b) => $b['totalQuantity'] - $a['totalQuantity']);

        return $itemsBorrowed;
    }

    private function buildItemEntries(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $itemEntries = [];
        foreach ($requests as $r) {
            foreach ($r->items as $item) {
                $itemEntries[] = [
                    // The row id, not item_id: one request can list the same item twice,
                    // and a duplicate id breaks every keyed list that shows these entries.
                    'id' => $r->id . ':' . $item->id,
                    'requestId' => (string) $r->id,
                    'requestDate' => $r->created_at->toIso8601String(),
                    'requestStatus' => $r->status,
                    'borrowDate' => $r->borrow_date ? $r->borrow_date->toIso8601String() : null,
                    'returnDate' => $r->return_date ? $r->return_date->toIso8601String() : null,
                    'returnedAt' => $r->returned_at ? $r->returned_at->toIso8601String() : null,
                    'purpose' => $r->purpose,
                    'itemId' => (string) $item->item_id,
                    'picture' => $this->pictureOf($item->item_id) ?? $item->picture,
                    'name' => $item->name,
                    'category' => $item->category,
                    'quantity' => $item->quantity,
                    'studentName' => $r->student ? ($r->student->first_name . ' ' . $r->student->last_name) : 'Unknown Student',
                    'studentEmail' => $r->student ? $r->student->email : 'N/A'
                ];
            }
        }

        return $itemEntries;
    }

    private function buildBorrowers(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $borrowersMap = [];
        foreach ($requests as $r) {
            if (!$r->student_id) continue;
            $studentId = $r->student_id;
            if (!isset($borrowersMap[$studentId])) {
                $borrowersMap[$studentId] = [
                    '_id' => (string) $studentId,
                    'studentName' => $r->student ? ($r->student->first_name . ' ' . $r->student->last_name) : 'Unknown Student',
                    'studentEmail' => $r->student ? $r->student->email : 'N/A',
                    'requestCount' => 0,
                    'totalItems' => 0
                ];
            }
            $borrowersMap[$studentId]['requestCount'] += 1;
            $borrowersMap[$studentId]['totalItems'] += $r->items->count();
        }
        $borrowers = array_values($borrowersMap);
        usort($borrowers, fn($a, $b) => $b['requestCount'] - $a['requestCount']);

        return $borrowers;
    }

    private function getLossAndDamageReport(Carbon $start, Carbon $end, array $filters = []): array
    {
        $query = ReplacementObligation::with(['student', 'borrowRequest'])
            ->whereBetween('incident_date', [$start, $end]);

        if (!empty($filters['student_id'])) {
            $query->whereIn('student_id', $filters['student_id']);
        }
        if (!empty($filters['class_code_id'])) {
            $query->whereHas('borrowRequest', function($q) use ($filters) {
                $q->whereIn('class_code_id', $filters['class_code_id']);
            });
        }
        if (!empty($filters['instructor_id'])) {
            $query->whereHas('borrowRequest', function($q) use ($filters) {
                $q->whereIn('instructor_id', $filters['instructor_id']);
            });
        }
        if (!empty($filters['custodian_id'])) {
            $query->whereHas('borrowRequest', function($q) use ($filters) {
                $q->whereIn('custodian_id', $filters['custodian_id']);
            });
        }

        // Newest first: the tracking list below shows the latest 30, not the oldest.
        $obligations = $query->orderByDesc('incident_date')->get();

        $prices = InventoryItem::withTrashed()->whereIn('id', $obligations->pluck('item_id')->unique())->pluck('unit_price', 'id');

        $todayStart = Carbon::today();
        $last7DaysStart = Carbon::now()->subDays(7)->startOfDay();
        $monthStart = Carbon::now()->startOfMonth();

        $lossAndDamageSummary = [
            'todayTotal' => $obligations->filter(fn($o) => $o->incident_date >= $todayStart)->count(),
            'todayMissing' => $obligations->filter(fn($o) => $o->incident_date >= $todayStart && $o->type === 'missing')->count(),
            'todayDamaged' => $obligations->filter(fn($o) => $o->incident_date >= $todayStart && $o->type === 'damaged')->count(),
            'last7DaysTotal' => $obligations->filter(fn($o) => $o->incident_date >= $last7DaysStart)->count(),
            'last7DaysMissing' => $obligations->filter(fn($o) => $o->incident_date >= $last7DaysStart && $o->type === 'missing')->count(),
            'last7DaysDamaged' => $obligations->filter(fn($o) => $o->incident_date >= $last7DaysStart && $o->type === 'damaged')->count(),
            'mtdTotal' => $obligations->filter(fn($o) => $o->incident_date >= $monthStart)->count(),
            'mtdMissing' => $obligations->filter(fn($o) => $o->incident_date >= $monthStart && $o->type === 'missing')->count(),
            'mtdDamaged' => $obligations->filter(fn($o) => $o->incident_date >= $monthStart && $o->type === 'damaged')->count(),
            'periodTotal' => $obligations->count(),
            'periodMissing' => $obligations->where('type', 'missing')->count(),
            'periodDamaged' => $obligations->where('type', 'damaged')->count(),
            // Value and progress of the period's cases
            // amount = units to replace, amount_paid = units already replaced
            'periodUnits' => (int) $obligations->sum('amount'),
            'periodUnitsReplaced' => (int) $obligations->sum('amount_paid'),
            'periodValue' => round((float) $obligations->sum(fn ($o) => (int) $o->amount * (float) ($prices[$o->item_id] ?? 0)), 2),
            'periodReplaced' => $obligations->where('status', 'replaced')->count(),
            'periodPending' => $obligations->where('status', '!=', 'replaced')->count(),
        ] + $this->writeOffTotals($start, $end);

        $lossAndDamageTracking = $obligations->slice(0, 30)->map(function ($o) {
            $req = $o->borrowRequest;
            return [
                '_id' => (string) $o->id,
                'type' => $o->type,
                'status' => $o->status,
                'itemName' => $o->item_name,
                'itemCategory' => $o->item_category,
                'amount' => $o->amount,
                'amountPaid' => $o->amount_paid,
                'incidentDate' => $o->incident_date ? $o->incident_date->toIso8601String() : null,
                'resolutionDate' => $o->resolution_date ? $o->resolution_date->toIso8601String() : null,
                'resolutionType' => $o->resolution_type,
                'studentName' => $o->borrowerName(),
                'requestId' => $o->borrow_request_id ? (string) $o->borrow_request_id : null,
                'requestStatus' => $req ? $req->status : null,
                'requestCreatedAt' => $req ? $req->created_at->toIso8601String() : null,
                'requestReturnedAt' => $req ? ($req->returned_at ? $req->returned_at->toIso8601String() : null) : null,
                'daysToResolve' => ($o->resolution_date && $o->incident_date) ? round($o->resolution_date->diffInHours($o->incident_date, true) / 24, 1) : null
            ];
        })->values()->toArray();

        return [
            'summary' => $lossAndDamageSummary,
            'tracking' => $lossAndDamageTracking
        ];
    }

    /**
     * Requests, items, late returns and damage per class or per instructor,
     * for the requests in the period.
     */
    protected function buildGroupBreakdown(\Illuminate\Database\Eloquent\Collection $requests, string $by, Carbon $now): array
    {
        $key = $by === 'class' ? 'class_code_id' : 'instructor_id';
        $ids = $requests->pluck($key)->filter()->unique()->values();
        $labels = $by === 'class'
            ? ClassCode::whereIn('id', $ids)->get()->mapWithKeys(fn ($c) => [$c->id => trim("{$c->course_code} - {$c->section}", ' -')])
            : User::whereIn('id', $ids)->get()->mapWithKeys(fn ($u) => [$u->id => trim("{$u->first_name} {$u->last_name}")]);

        $rows = [];
        foreach ($requests->groupBy(fn ($r) => $r->{$key} ?: 0) as $id => $group) {
            $late = $group->filter(function ($r) use ($now) {
                if (!$r->return_date) return false;
                if ($r->returned_at) return $r->returned_at->gt($r->return_date);
                return in_array($r->status, BorrowRequest::OUT_STATUSES, true) && $r->return_date->lt($now);
            })->count();
            $lines = $group->flatMap(fn ($r) => $r->items);
            $rows[] = [
                'id' => (string) $id,
                'label' => $id ? ($labels[$id] ?? 'Unknown') : ($by === 'class' ? 'No class' : 'No instructor'),
                'requests' => $group->count(),
                'units' => (int) $lines->sum('quantity'),
                'late' => $late,
                'damaged' => $lines->where('inspection_status', 'damaged')->count(),
                'missing' => $lines->where('inspection_status', 'missing')->count(),
            ];
        }
        usort($rows, fn ($a, $b) => $b['requests'] <=> $a['requests']);
        return $rows;
    }

    /**
     * What the lab's equipment is worth, by category: owned units (on the
     * shelf, on loan and under repair) times the unit price entered on the item.
     */
    private function buildValuation(\Illuminate\Database\Eloquent\Collection $items): array
    {
        $out = $this->outByItem($items->pluck('id')->map(fn ($id) => (int) $id)->all());
        $cats = [];
        $totals = ['items' => 0, 'priced' => 0, 'units' => 0, 'value' => 0.0];
        foreach ($items as $item) {
            $units = max(0, (int) $item->quantity) + max(0, (int) $item->donations) + ($out[$item->id] ?? 0) + (int) ($item->under_repair ?? 0);
            $price = (float) ($item->unit_price ?? 0);
            $cat = $item->category ?: 'Uncategorized';
            $cats[$cat] ??= ['category' => $cat, 'items' => 0, 'priced' => 0, 'units' => 0, 'value' => 0.0];
            $cats[$cat]['items']++;
            $cats[$cat]['units'] += $units;
            $totals['items']++;
            $totals['units'] += $units;
            if ($price > 0) {
                $cats[$cat]['priced']++;
                $cats[$cat]['value'] += $units * $price;
                $totals['priced']++;
                $totals['value'] += $units * $price;
            }
        }
        $rows = array_values(array_map(fn ($c) => ['value' => round($c['value'], 2)] + $c, $cats));
        usort($rows, fn ($a, $b) => $b['value'] <=> $a['value'] ?: strcmp($a['category'], $b['category']));
        $totals['value'] = round($totals['value'], 2);
        return ['totals' => $totals, 'categories' => $rows];
    }

    /** Units currently out on requests and walk-ins, by item id. */
    private function outByItem(array $itemIds): array
    {
        $out = [];
        $lines = \App\Models\BorrowRequestItem::whereHas('borrowRequest', fn ($q) => $q->whereIn('status', BorrowRequest::OUT_STATUSES))
            ->selectRaw('item_id, SUM(quantity) as units')->groupBy('item_id')->get();
        foreach ($lines as $l) $out[(int) $l->item_id] = (int) $l->units;
        try {
            foreach (\App\Services\AvailabilityService::walkInsOut($itemIds) as $id => $units) {
                $out[(int) $id] = ($out[(int) $id] ?? 0) + (int) $units;
            }
        } catch (\Throwable $e) {
            // walk-ins are a bonus here; the request loans alone still value correctly
        }
        return $out;
    }

    /**
     * Items nobody borrowed in the period (requests or walk-ins): candidates
     * to store away or dispose of. Each says when it was last borrowed.
     */
    private function buildUnusedItems(Carbon $start, Carbon $end, \Illuminate\Database\Eloquent\Collection $items): array
    {
        $used = \App\Models\BorrowRequestItem::whereHas('borrowRequest', fn ($q) => $q->whereBetween('created_at', [$start, $end]))
            ->distinct()->pluck('item_id')->map(fn ($id) => (int) $id)->all();
        $usedWalkIn = DB::table('stock_movements')->where('type', 'walk_in_out')->whereBetween('created_at', [$start, $end])
            ->distinct()->pluck('item_id')->map(fn ($id) => (int) $id)->all();
        $used = array_flip(array_merge($used, $usedWalkIn));

        $lastBorrowed = DB::table('borrow_request_items')
            ->join('borrow_requests', 'borrow_requests.id', '=', 'borrow_request_items.borrow_request_id')
            ->selectRaw('borrow_request_items.item_id, MAX(borrow_requests.created_at) as last_at')
            ->groupBy('borrow_request_items.item_id')->pluck('last_at', 'item_id');

        return $items->reject(fn ($i) => isset($used[(int) $i->id]))
            ->map(fn ($i) => [
                'itemId' => (string) $i->id,
                'name' => $i->name,
                'specification' => $i->specification,
                'category' => $i->category,
                'location' => $i->location,
                'owned' => max(0, (int) $i->quantity) + max(0, (int) $i->donations) + (int) ($i->under_repair ?? 0),
                'lastBorrowedAt' => isset($lastBorrowed[$i->id]) ? Carbon::parse($lastBorrowed[$i->id])->toIso8601String() : null,
            ])
            ->sortBy([['lastBorrowedAt', 'asc'], ['name', 'asc']])
            ->values()->all();
    }

    /** All stock ins and outs in the period, totalled by kind, from the ledger. */
    private function buildMovementSummary(Carbon $start, Carbon $end): array
    {
        // "change" is a reserved word in MySQL: quote it the way the driver wants.
        $c = DB::getQueryGrammar()->wrap('change');
        $rows = DB::table('stock_movements')->whereBetween('created_at', [$start, $end])
            ->selectRaw("type, COUNT(*) as entries, SUM(CASE WHEN {$c} > 0 THEN {$c} ELSE 0 END) as units_in, SUM(CASE WHEN {$c} < 0 THEN -{$c} ELSE 0 END) as units_out")
            ->groupBy('type')->get();
        return $rows->map(fn ($r) => [
            'type' => $r->type,
            'label' => \App\Services\StockLedger::TYPES[$r->type] ?? ucfirst(str_replace('_', ' ', $r->type)),
            'entries' => (int) $r->entries,
            'unitsIn' => (int) $r->units_in,
            'unitsOut' => (int) $r->units_out,
        ])->sortByDesc(fn ($r) => $r['unitsIn'] + $r['unitsOut'])->values()->all();
    }

    /** Units written off in the period and their value at the item's unit price. */
    private function writeOffTotals(Carbon $start, Carbon $end): array
    {
        $rows = DB::table('stock_movements')
            ->leftJoin('inventory_items', 'inventory_items.id', '=', 'stock_movements.item_id')
            ->where('stock_movements.type', 'disposal')
            ->whereBetween('stock_movements.created_at', [$start, $end])
            ->get(['stock_movements.change', 'stock_movements.repair_before', 'stock_movements.repair_after', 'inventory_items.unit_price']);
        $units = 0; $value = 0.0;
        foreach ($rows as $r) {
            $u = max(0, -(int) $r->change) + max(0, (int) ($r->repair_before ?? 0) - (int) ($r->repair_after ?? 0));
            $units += $u;
            $value += $u * (float) ($r->unit_price ?? 0);
        }
        return ['writtenOffUnits' => $units, 'writtenOffValue' => round($value, 2)];
    }

    private function getInventoryReport(Carbon $start, Carbon $end, \Illuminate\Database\Eloquent\Collection $requests, array $itemsBorrowed, array $filters = []): array
    {
        $currentItems = InventoryItem::where('archived', false)->get();
        $adjustments = $this->getStockAdjustments($start, $end);
        $stockAlerts = $this->buildStockAlerts($currentItems);

        return [
            'summary' => $this->buildInventorySummary($start, $end, $currentItems, $adjustments, $stockAlerts),
            'requiredItems' => $this->buildRequiredItems($currentItems),
            'mostBorrowedItems' => array_slice($itemsBorrowed, 0, 10),
            'itemsCurrentlyOut' => $this->buildItemsCurrentlyOut($filters),
            'damageRateItems' => $this->buildDamageRateItems($start, $end, $filters),
            'eomVariance' => $this->buildEomVariance($currentItems),
            'varianceDrivers' => $this->buildVarianceDrivers($requests),
            'stockAlerts' => $stockAlerts,
            'stockAdjustments' => $this->buildStockAdjustments($adjustments),
            'donationRecords' => $this->buildDonationRecords($start, $end),
            'valuation' => $this->buildValuation($currentItems),
            'unusedItems' => $this->buildUnusedItems($start, $end, $currentItems),
            'movementSummary' => $this->buildMovementSummary($start, $end)
        ];
    }

    /**
     * Item donations received in the period, one row per donor contribution.
     * Excludes the sentinel donor used for stock adjustments — those are real
     * inventory corrections, not gifts, and are reported separately.
     */
    private function buildDonationRecords(Carbon $start, Carbon $end): array
    {
        return Donation::with(['deed', 'creator'])
            ->where('donor_name', '!=', 'Custodian Stock Adjustment')
            ->whereBetween('created_at', [$start, $end])
            ->orderBy('created_at', 'desc')
            ->limit(300)
            ->get()
            ->map(fn($d) => [
                'id' => (string) $d->id,
                'receiptNumber' => $d->receipt_number,
                'donorName' => $d->donor_name,
                'itemName' => $d->item_name,
                'quantity' => (int) $d->quantity,
                'unit' => $d->unit,
                'purpose' => $d->purpose,
                'notes' => $d->notes,
                'inventoryAction' => $d->inventory_action,
                'date' => $d->date ? $d->date->toIso8601String() : null,
                'createdAt' => $d->created_at->toIso8601String(),
                // Declared value and deed; null / pending on older records.
                'unitCost' => isset($d->unit_cost) ? (float) $d->unit_cost : null,
                'totalValue' => isset($d->unit_cost) ? round((float) $d->unit_cost * (int) $d->quantity, 2) : null,
                'deedStatus' => $d->deed_status ?? 'pending',
                // For the details window: the item's photo and the deed it was given under.
                'inventoryItemId' => $d->inventory_item_id ? (string) $d->inventory_item_id : null,
                'picture' => $this->pictureOf($d->inventory_item_id),
                'recordedBy' => $d->creator ? trim($d->creator->first_name . ' ' . $d->creator->last_name) : null,
                'deed' => $d->deed ? [
                    'id' => (string) $d->deed->id,
                    'reference' => $d->deed->reference,
                    'representativeName' => $d->deed->representative_name,
                    'submitterEmail' => $d->deed->submitter_email,
                    'program' => $d->deed->program,
                    'dateDonated' => $d->deed->date_donated?->toDateString(),
                    'orNumber' => $d->deed->or_number,
                    'declaredTotal' => $d->deed->declared_total !== null ? (float) $d->deed->declared_total : null,
                    'notes' => $d->deed->notes,
                    'files' => array_values($d->deed->files ?? []),
                ] : null,
            ])
            ->values()
            ->toArray();
    }

    /**
     * Manual stock adjustments (Restock / Loss-Damage) recorded by custodians via the
     * Adjust Stock action. These are stored in the inventory activity log with a
     * `metadata.adjustment` block and a quantity change — NOT as Donation rows.
     * Borrow-driven stock movements (walk-in / confidential) are excluded so the
     * Restocked / Loss-Damage totals reflect deliberate adjustments only.
     */
    private function getStockAdjustments(Carbon $start, Carbon $end): \Illuminate\Support\Collection
    {
        return InventoryActivityLog::whereBetween('timestamp', [$start, $end])
            ->orderBy('timestamp', 'desc')
            ->get()
            ->filter(function ($log) {
                $meta = $log->metadata ?? [];
                if (!isset($meta['adjustment'])) return false;
                $reason = trim((string) ($meta['adjustment']['reason'] ?? ''));
                return !preg_match('/^(walk-in|confidential)/i', $reason);
            })
            ->map(function ($log) {
                $adj = $log->metadata['adjustment'] ?? [];
                $delta = 0;
                $before = null;
                $after = null;
                foreach (($log->changes ?? []) as $c) {
                    if (in_array($c['field'] ?? '', ['quantity', 'donations'], true)) {
                        $delta += (int) ($c['newValue'] ?? 0) - (int) ($c['oldValue'] ?? 0);
                        $before = ($before ?? 0) + (int) ($c['oldValue'] ?? 0);
                        $after = ($after ?? 0) + (int) ($c['newValue'] ?? 0);
                    }
                }
                // Fall back to the declared type if no numeric delta was captured.
                if ($delta === 0 && ($adj['type'] ?? '') === 'subtract') $delta = 0;
                return (object) [
                    'id' => $log->id,
                    'item_id' => $log->entity_id,
                    'actor' => $log->user_name,
                    'actor_role' => $log->user_role,
                    'before' => $before,
                    'after' => $after,
                    'item_name' => $log->entity_name,
                    'quantity' => $delta,
                    'purpose' => trim((string) ($adj['reason'] ?? '')),
                    'notes' => '',
                    'created_at' => $log->timestamp,
                    'date' => $log->timestamp,
                ];
            })
            ->values();
    }

    /**
     * Items that need attention now: nothing on the shelf ('out'), or the
     * good units owned at or below the item's reorder level ('low').
     * Out first, then the lowest stock.
     */
    private function buildStockAlerts(\Illuminate\Database\Eloquent\Collection $items): array
    {
        $out = \App\Services\AvailabilityService::currentlyOut($items->pluck('id')->map(fn ($id) => (int) $id)->all());
        $rows = [];
        foreach ($items as $item) {
            $shelf = max(0, (int) $item->quantity) + max(0, (int) $item->donations);
            $owned = $shelf + ($out[$item->id] ?? 0);
            $reorder = $item->reorder_level !== null ? (int) $item->reorder_level : null;
            $level = \App\Services\StockLedger::level($shelf, $owned, $reorder);
            if ($level === 'in') {
                continue;
            }
            $rows[] = [
                // Older dashboard fields
                '_id' => (string) $item->id,
                'name' => $item->name,
                'picture' => $item->picture,
                'quantity' => $shelf,
                'itemId' => (string) $item->id,
                'itemName' => $item->name,
                'specification' => $item->specification,
                'category' => $item->category,
                'location' => $item->location,
                'unit' => $item->unit,
                'status' => $level,
                'onShelf' => $shelf,
                'onLoan' => $out[$item->id] ?? 0,
                'owned' => $owned,
                'underRepair' => (int) ($item->under_repair ?? 0),
                'reorderLevel' => $reorder,
                // How many to buy to get back above the reorder level.
                'suggestedOrder' => $reorder !== null ? max(0, $reorder + 1 - $owned) : null,
            ];
        }
        usort($rows, fn ($a, $b) => [$a['status'] === 'out' ? 0 : 1, $a['owned']] <=> [$b['status'] === 'out' ? 0 : 1, $b['owned']]);
        return $rows;
    }

    private function buildInventorySummary(Carbon $start, Carbon $end, \Illuminate\Database\Eloquent\Collection $currentItems, \Illuminate\Support\Collection $adjustments, array $stockAlerts = []): array
    {
        $totalStockQty = $currentItems->sum('quantity');
        $totalEomQty = $currentItems->sum('eom_count');
        $totalDonationsQty = $currentItems->sum('donations');
        $requiredCount = $currentItems->where('is_required', true)->count();
        $lowStockCount = count(array_filter($stockAlerts, fn ($a) => $a['status'] === 'low'));
        $outOfStockCount = count(array_filter($stockAlerts, fn ($a) => $a['status'] === 'out'));
        $underRepairCount = (int) $currentItems->sum('under_repair');

        $totalAdjustedAdded = $adjustments->filter(fn($a) => $a->quantity > 0)->sum('quantity');
        $totalAdjustedDeducted = abs($adjustments->filter(fn($a) => $a->quantity < 0)->sum('quantity'));

        return [
            'currentCount' => $totalStockQty,
            'eomCount' => $totalEomQty,
            'variance' => $totalStockQty + $totalDonationsQty - $totalEomQty,
            'donations' => $totalDonationsQty,
            'requiredCount' => $requiredCount,
            'lowStockCount' => $lowStockCount,
            'outOfStockCount' => $outOfStockCount,
            'underRepairUnits' => $underRepairCount,
            'stockAdjustmentsAdded' => $totalAdjustedAdded,
            'stockAdjustmentsDeducted' => $totalAdjustedDeducted,
            'stockAdjustmentsCount' => $adjustments->count()
        ];
    }

    private function buildRequiredItems(\Illuminate\Database\Eloquent\Collection $currentItems): array
    {
        return $currentItems->where('is_required', true)->sortByDesc('quantity')->slice(0, 20)->map(function ($i) {
            return [
                'id' => (string) $i->id,
                'name' => $i->name,
                'category' => $i->category,
                'quantity' => $i->quantity,
                'eomCount' => $i->eom_count,
                'variance' => $i->quantity - $i->eom_count,
                'donations' => $i->donations
            ];
        })->values()->toArray();
    }

    private function buildItemsCurrentlyOut(array $filters = []): array
    {
        $outItemsMap = [];
        // pending_return items are still physically out until a custodian checks them in.
        $query = BorrowRequest::with('items')->whereIn('status', BorrowRequest::OUT_STATUSES);
        if (!empty($filters['class_code_id'])) $query->whereIn('class_code_id', $filters['class_code_id']);
        if (!empty($filters['instructor_id'])) $query->whereIn('instructor_id', $filters['instructor_id']);
        if (!empty($filters['student_id'])) $query->whereIn('student_id', $filters['student_id']);
        if (!empty($filters['custodian_id'])) $query->whereIn('custodian_id', $filters['custodian_id']);
        $activeBorrowings = $query->get();
        foreach ($activeBorrowings as $b) {
            foreach ($b->items as $item) {
                $itemId = $item->item_id;
                if (!isset($outItemsMap[$itemId])) {
                    $outItemsMap[$itemId] = [
                        '_id' => (string) $itemId,
                        'name' => $item->name,
                        'category' => $item->category,
                        'quantityOut' => 0,
                        'totalStock' => 0
                    ];
                }
                $outItemsMap[$itemId]['quantityOut'] += $item->quantity;
            }
        }
        foreach ($outItemsMap as $itemId => $outData) {
            $invItem = InventoryItem::find($itemId);
            if ($invItem) {
                $outItemsMap[$itemId]['totalStock'] = $invItem->quantity;
            }
        }
        $itemsCurrentlyOut = array_values($outItemsMap);
        usort($itemsCurrentlyOut, fn($a, $b) => $b['quantityOut'] - $a['quantityOut']);
        return array_slice($itemsCurrentlyOut, 0, 20);
    }

    private function buildDamageRateItems(Carbon $start, Carbon $end, array $filters = []): array
    {
        $inspectedItemsMap = [];
        $query = BorrowRequest::with('items')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('status', ['returned', 'missing', 'resolved']);
        if (!empty($filters['class_code_id'])) $query->whereIn('class_code_id', $filters['class_code_id']);
        if (!empty($filters['instructor_id'])) $query->whereIn('instructor_id', $filters['instructor_id']);
        if (!empty($filters['student_id'])) $query->whereIn('student_id', $filters['student_id']);
        if (!empty($filters['custodian_id'])) $query->whereIn('custodian_id', $filters['custodian_id']);
        $completedRequests = $query->get();
        foreach ($completedRequests as $r) {
            foreach ($r->items as $item) {
                if (!$item->inspection_status) continue;
                $itemId = $item->item_id;
                if (!isset($inspectedItemsMap[$itemId])) {
                    $inspectedItemsMap[$itemId] = [
                        'id' => (string) $itemId,
                        'name' => $item->name,
                        'category' => $item->category,
                        'totalInspected' => 0,
                        'damaged' => 0,
                        'missing' => 0
                    ];
                }
                $inspectedItemsMap[$itemId]['totalInspected'] += 1;
                if ($item->inspection_status === 'damaged') {
                    $inspectedItemsMap[$itemId]['damaged'] += 1;
                } elseif ($item->inspection_status === 'missing') {
                    $inspectedItemsMap[$itemId]['missing'] += 1;
                }
            }
        }
        $damageRateItems = [];
        foreach ($inspectedItemsMap as $itemId => $ins) {
            if ($ins['totalInspected'] >= 2) {
                $ins['incidentRate'] = round((($ins['damaged'] + $ins['missing']) / $ins['totalInspected']) * 100, 1);
                $damageRateItems[] = $ins;
            }
        }
        usort($damageRateItems, fn($a, $b) => $b['incidentRate'] <=> $a['incidentRate']);
        return array_slice($damageRateItems, 0, 10);
    }

    private function buildEomVariance(\Illuminate\Database\Eloquent\Collection $currentItems): array
    {
        // On hand includes donated stock, the same as the inventory page.
        return $currentItems->filter(fn($i) => ($i->quantity + $i->donations - $i->eom_count) !== 0)->map(function ($i) {
            return [
                '_id' => (string) $i->id,
                'name' => $i->name,
                'category' => $i->category,
                'picture' => $i->picture,
                'quantity' => $i->quantity + $i->donations,
                'eomCount' => $i->eom_count,
                'variance' => $i->quantity + $i->donations - $i->eom_count
            ];
        })->sortByDesc(fn($i) => abs($i['variance']))->slice(0, 200)->values()->toArray();
    }

    private function buildVarianceDrivers(\Illuminate\Database\Eloquent\Collection $requests): array
    {
        $varianceDriversMap = [];
        foreach ($requests as $r) {
            foreach ($r->items as $item) {
                $itemId = $item->item_id;
                if (!isset($varianceDriversMap[$itemId])) {
                    $varianceDriversMap[$itemId] = [
                        '_id' => (string) $itemId,
                        'name' => $item->name,
                        'category' => $item->category,
                        'requestCount' => 0,
                        'totalBorrowedQuantity' => 0,
                        'latestRequestId' => (string) $r->id,
                        'latestRequestDate' => $r->created_at->toIso8601String(),
                        'latestRequestStatus' => $r->status,
                        'studentName' => $r->student ? ($r->student->first_name . ' ' . $r->student->last_name) : 'Unknown Student',
                        'studentEmail' => $r->student ? $r->student->email : 'N/A',
                        'studentProfilePhotoUrl' => $r->student ? $r->student->profile_photo_url : null
                    ];
                }
                $varianceDriversMap[$itemId]['requestCount'] += 1;
                $varianceDriversMap[$itemId]['totalBorrowedQuantity'] += $item->quantity;
            }
        }
        $varianceDrivers = array_values($varianceDriversMap);
        usort($varianceDrivers, fn($a, $b) => $b['totalBorrowedQuantity'] - $a['totalBorrowedQuantity']);
        return array_slice($varianceDrivers, 0, 20);
    }

    private function buildStockAdjustments(\Illuminate\Support\Collection $adjustments): array
    {
        return $adjustments->sortByDesc('created_at')->map(function ($a) {
            return [
                'id' => (string) $a->id,
                'itemName' => $a->item_name,
                'quantity' => $a->quantity,
                'purpose' => $a->purpose,
                'notes' => $a->notes,
                'createdAt' => $a->created_at->toIso8601String(),
                'date' => $a->date ? $a->date->toIso8601String() : null,
                // For the details window.
                'itemId' => isset($a->item_id) ? (string) $a->item_id : null,
                'picture' => $this->pictureOf($a->item_id ?? null),
                'adjustedBy' => $a->actor ?? null,
                'adjustedByRole' => $a->actor_role ?? null,
                'countBefore' => $a->before ?? null,
                'countAfter' => $a->after ?? null,
            ];
        })->values()->toArray();
    }

    private function getReplacementReport(array $filters = []): array
    {
        $query = ReplacementObligation::query();
        if (!empty($filters['student_id'])) {
            $query->whereIn('student_id', $filters['student_id']);
        }
        if (!empty($filters['class_code_id'])) {
            $query->whereHas('borrowRequest', function($q) use ($filters) {
                $q->whereIn('class_code_id', $filters['class_code_id']);
            });
        }
        if (!empty($filters['instructor_id'])) {
            $query->whereHas('borrowRequest', function($q) use ($filters) {
                $q->whereIn('instructor_id', $filters['instructor_id']);
            });
        }
        if (!empty($filters['custodian_id'])) {
            $query->whereHas('borrowRequest', function($q) use ($filters) {
                $q->whereIn('custodian_id', $filters['custodian_id']);
            });
        }
        $allObligations = $query->get();
        $sixMonthsAgo = Carbon::now()->subMonths(6)->startOfMonth();

        return [
            'summary' => $this->buildReplacementSummary($allObligations),
            'resolutionBreakdown' => $this->buildResolutionBreakdown($allObligations),
            'avgResolutionDays' => $this->calculateAvgResolutionDays($allObligations),
            'obligationsByCategory' => $this->buildObligationsByCategory($allObligations),
            'monthlyActivity' => $this->buildReplacementMonthlyActivity($sixMonthsAgo, $filters),
            'donationTotals' => $this->buildDonationTotals($sixMonthsAgo)
        ];
    }

    private function buildReplacementSummary(Collection $allObligations): array
    {
        $totalItemsPending = $allObligations->where('status', 'pending')->sum(fn($o) => $o->amount - $o->amount_paid);
        $totalItemsReplaced = $allObligations->where('status', 'replaced')->sum('amount_paid');

        return [
            'totalItemsPending' => $totalItemsPending,
            'totalItemsReplaced' => $totalItemsReplaced,
            'totalObligations' => $allObligations->count(),
            'pendingCount' => $allObligations->where('status', 'pending')->count()
        ];
    }

    private function buildResolutionBreakdown(Collection $allObligations): array
    {
        $resolutionBreakdown = [];
        $resolutionGroup = $allObligations->where('status', 'replaced')->groupBy('resolution_type');
        foreach ($resolutionGroup as $type => $group) {
            $resolutionBreakdown[] = [
                'type' => $type ?: 'replacement',
                'count' => $group->count(),
                'total' => $group->sum('amount_paid'),
                'totalAmount' => $group->sum('amount_paid')
            ];
        }
        return $resolutionBreakdown;
    }

    private function calculateAvgResolutionDays(Collection $allObligations): float
    {
        $resolvedObligations = $allObligations->where('status', 'replaced')
            ->whereNotNull('resolution_date')
            ->whereNotNull('incident_date');
        $totalResolutionDays = 0;
        $resolvedCount = 0;
        foreach ($resolvedObligations as $o) {
            $totalResolutionDays += $o->resolution_date->diffInHours($o->incident_date, true) / 24;
            $resolvedCount++;
        }
        return $resolvedCount > 0 ? round($totalResolutionDays / $resolvedCount, 1) : 0.0;
    }

    private function buildObligationsByCategory(Collection $allObligations): array
    {
        $obligationsByCategory = [];
        $oblCategoryGroup = $allObligations->groupBy('item_category');
        foreach ($oblCategoryGroup as $category => $group) {
            $obligationsByCategory[] = [
                'category' => $category ?: 'Uncategorized',
                'count' => $group->count(),
                'totalAmount' => $group->sum('amount'),
                'pendingAmount' => $group->where('status', 'pending')->sum(fn($o) => $o->amount - $o->amount_paid)
            ];
        }
        usort($obligationsByCategory, fn($a, $b) => $b['count'] - $a['count']);
        return array_slice($obligationsByCategory, 0, 10);
    }

    private function buildReplacementMonthlyActivity(Carbon $sixMonthsAgo, array $filters = []): array
    {
        $monthlyActivity = [];
        $resolvedIn6MonthsQuery = ReplacementObligation::where('status', 'replaced')
            ->where('resolution_date', '>=', $sixMonthsAgo);
        if (!empty($filters['student_id'])) {
            $resolvedIn6MonthsQuery->whereIn('student_id', $filters['student_id']);
        }
        if (!empty($filters['class_code_id'])) {
            $resolvedIn6MonthsQuery->whereHas('borrowRequest', fn($q) => $q->whereIn('class_code_id', $filters['class_code_id']));
        }
        if (!empty($filters['instructor_id'])) {
            $resolvedIn6MonthsQuery->whereHas('borrowRequest', fn($q) => $q->whereIn('instructor_id', $filters['instructor_id']));
        }
        if (!empty($filters['custodian_id'])) {
            $resolvedIn6MonthsQuery->whereHas('borrowRequest', fn($q) => $q->whereIn('custodian_id', $filters['custodian_id']));
        }
        
        $resolvedIn6Months = $resolvedIn6MonthsQuery->get()
            ->groupBy(fn($o) => $o->resolution_date->format('Y-m'));

        for ($i = 5; $i >= 0; $i--) {
            $date = Carbon::now()->subMonths($i);
            $key = $date->format('Y-m');
            $group = $resolvedIn6Months[$key] ?? collect();
            $monthlyActivity[] = [
                'year' => $date->year,
                'month' => $date->month,
                'collected' => $group->sum('amount_paid'),
                'totalAmount' => $group->sum('amount_paid'),
                'count' => $group->count()
            ];
        }

        return $monthlyActivity;
    }

    private function buildDonationTotals(Carbon $sixMonthsAgo): array
    {
        $donationTotals = [];
        $donationsIn6Months = Donation::where('donor_name', '!=', 'Custodian Stock Adjustment')
            ->where('created_at', '>=', $sixMonthsAgo)
            ->get()
            ->groupBy(fn($d) => $d->created_at->format('Y-m') . '|' . $d->item_name);

        foreach ($donationsIn6Months as $compKey => $group) {
            list($yearMonth, $itemName) = explode('|', $compKey);
            $date = Carbon::parse($yearMonth . '-01');
            $donationTotals[] = [
                'year' => $date->year,
                'month' => $date->month,
                'itemName' => $itemName,
                'count' => $group->count(),
                'totalQuantity' => $group->sum('quantity')
            ];
        }

        return $donationTotals;
    }

    private function getStudentRiskReport(Carbon $start, Carbon $end, Carbon $now, array $filters = []): array
    {
        return [
            'repeatOffenders' => $this->buildRepeatOffenders($filters),
            'highIncidentStudents' => $this->buildHighIncidentStudents($start, $end, $filters),
            'overdueStudents' => $this->buildOverdueStudents($now, $filters),
            'trustScores' => $this->buildTrustScores($start, $end, $filters)
        ];
    }

    private function buildRepeatOffenders(array $filters = []): array
    {
        $query = ReplacementObligation::where('status', 'pending')
            ->with('student');
        if (!empty($filters['student_id'])) $query->whereIn('student_id', $filters['student_id']);
        if (!empty($filters['class_code_id'])) $query->whereHas('borrowRequest', fn($q) => $q->whereIn('class_code_id', $filters['class_code_id']));
        if (!empty($filters['instructor_id'])) $query->whereHas('borrowRequest', fn($q) => $q->whereIn('instructor_id', $filters['instructor_id']));
        if (!empty($filters['custodian_id'])) $query->whereHas('borrowRequest', fn($q) => $q->whereIn('custodian_id', $filters['custodian_id']));
        
        return $query->get()
            ->groupBy('student_id')
            ->map(function ($group) {
                $student = $group->first()->student;
                return [
                    '_id' => (string) $group->first()->student_id,
                    'studentName' => $student ? ($student->first_name . ' ' . $student->last_name) : 'Unknown Student',
                    'studentEmail' => $student ? $student->email : 'N/A',
                    'profilePhotoUrl' => $student ? $student->profile_photo_url : null,
                    'activeObligations' => $group->count(),
                    'totalBalance' => $group->sum(fn($o) => $o->amount - $o->amount_paid)
                ];
            })->sortByDesc('activeObligations')->slice(0, 10)->values()->toArray();
    }

    private function buildHighIncidentStudents(Carbon $start, Carbon $end, array $filters = []): array
    {
        $incidents = $this->requestIncidents($start, $end, $filters)
            ->concat($this->walkInIncidents($start, $end, $filters));

        $students = User::whereIn('id', $incidents->pluck('studentId')->unique())->get()->keyBy('id');

        return $incidents->groupBy('studentId')
            ->map(function ($group, $studentId) use ($students) {
                $student = $students->get($studentId);
                return [
                    '_id' => (string) $studentId,
                    'studentName' => $student ? ($student->first_name . ' ' . $student->last_name) : 'Unknown Student',
                    'studentEmail' => $student ? $student->email : 'N/A',
                    'profilePhotoUrl' => $student ? $student->profile_photo_url : null,
                    'incidents' => $group->count(),
                    'missingCount' => $group->where('type', 'missing')->count(),
                    'damagedCount' => $group->where('type', 'damaged')->count()
                ];
            })->sortByDesc('incidents')->slice(0, 10)->values()->toArray();
    }

    /** Borrow-request incidents as ['studentId', 'type'] rows. */
    private function requestIncidents(Carbon $start, Carbon $end, array $filters): Collection
    {
        $query = ReplacementObligation::whereBetween('incident_date', [$start, $end]);
        if (!empty($filters['student_id'])) $query->whereIn('student_id', $filters['student_id']);
        if (!empty($filters['class_code_id'])) $query->whereHas('borrowRequest', fn($q) => $q->whereIn('class_code_id', $filters['class_code_id']));
        if (!empty($filters['instructor_id'])) $query->whereHas('borrowRequest', fn($q) => $q->whereIn('instructor_id', $filters['instructor_id']));
        if (!empty($filters['custodian_id'])) $query->whereHas('borrowRequest', fn($q) => $q->whereIn('custodian_id', $filters['custodian_id']));

        return $query->get(['student_id', 'type'])
            ->map(fn($o) => ['studentId' => (string) $o->student_id, 'type' => $o->type])
            ->toBase();
    }

    /** Walk-in incidents as ['studentId', 'type'] rows. */
    private function walkInIncidents(Carbon $start, Carbon $end, array $filters): Collection
    {
        // Walk-in damage counts toward a student's record too. Walk-ins have no
        // instructor or custodian, so those filters exclude them entirely.
        if (!empty($filters['instructor_id']) || !empty($filters['custodian_id'])) {
            return collect();
        }

        $studentIds = !empty($filters['student_id']) ? array_map('intval', $filters['student_id']) : null;
        if (!empty($filters['class_code_id'])) {
            $enrolled = StudentIncidents::studentIdsForClasses($filters['class_code_id']);
            $studentIds = $studentIds === null ? $enrolled : array_values(array_intersect($studentIds, $enrolled));
        }

        return StudentIncidents::collect([
            'from' => $start,
            'to' => $end,
            'studentIds' => $studentIds,
            'includeRequests' => false,
        ])->map(fn(array $i) => ['studentId' => $i['studentId'], 'type' => $i['type']]);
    }

    private function buildOverdueStudents(Carbon $now, array $filters = []): array
    {
        $query = BorrowRequest::overdue($now)
            ->with('student');
        if (!empty($filters['student_id'])) $query->whereIn('student_id', $filters['student_id']);
        if (!empty($filters['class_code_id'])) $query->whereIn('class_code_id', $filters['class_code_id']);
        if (!empty($filters['instructor_id'])) $query->whereIn('instructor_id', $filters['instructor_id']);
        if (!empty($filters['custodian_id'])) $query->whereIn('custodian_id', $filters['custodian_id']);
        
        return $query->get()
            ->groupBy('student_id')
            ->map(function ($group) use ($now) {
                $student = $group->first()->student;
                $oldestReturn = $group->min('return_date');
                return [
                    '_id' => (string) $group->first()->student_id,
                    'studentName' => $student ? ($student->first_name . ' ' . $student->last_name) : 'Unknown Student',
                    'studentEmail' => $student ? $student->email : 'N/A',
                    'profilePhotoUrl' => $student ? $student->profile_photo_url : null,
                    'overdueCount' => $group->count(),
                    'oldestDue' => $oldestReturn ? $oldestReturn->toIso8601String() : null,
                    'daysOverdue' => $oldestReturn ? round($now->diffInHours($oldestReturn, true) / 24, 1) : 0
                ];
            })->sortByDesc('daysOverdue')->slice(0, 10)->values()->toArray();
    }

    private function buildTrustScores(Carbon $start, Carbon $end, array $filters = []): array
    {
        $query = BorrowRequest::whereBetween('created_at', [$start, $end])
            ->whereNotNull('student_id');
        if (!empty($filters['student_id'])) $query->whereIn('student_id', $filters['student_id']);
        if (!empty($filters['class_code_id'])) $query->whereIn('class_code_id', $filters['class_code_id']);
        if (!empty($filters['instructor_id'])) $query->whereIn('instructor_id', $filters['instructor_id']);
        if (!empty($filters['custodian_id'])) $query->whereIn('custodian_id', $filters['custodian_id']);

        $activeStudentIds = $query->groupBy('student_id')
            ->orderByRaw('MAX(created_at) DESC')
            ->limit(50)
            ->pluck('student_id');

        $studentRecords = User::where('role', 'student')
            ->whereIn('id', $activeStudentIds)
            ->get();

        $trustScores = [];
        foreach ($studentRecords as $student) {
            $stats = StudentStatisticsService::computeStudentStatistics($student->id, '180d');
            $trustScores[] = [
                '_id' => (string) $student->id,
                'studentName' => trim("{$student->first_name} {$student->last_name}") ?: 'Unknown',
                'studentEmail' => $student->email,
                'profilePhotoUrl' => $student->profile_photo_url,
                'trustScore' => $stats['trustScore']['score'],
                'trustTier' => $stats['trustScore']['tier'],
                'trustTierLabel' => $stats['trustScore']['tierLabel'],
                'totalPenalties' => $stats['trustScore']['totalPenalties'],
                'totalBonuses' => $stats['trustScore']['totalBonuses'],
                'requestsTotal' => $stats['requests']['total'],
                'requestsReturned' => $stats['requests']['returned'],
                'activeObligations' => $stats['replacement']['pendingCount'],
                'dataQuality' => $stats['dataQuality']
            ];
        }
        return $trustScores;
    }

    /**
     * GET /api/reports/analytics
     */
    public function getReport(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, ['instructor', 'custodian', 'superadmin', 'admin'])) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $period = $request->query('period', 'month');
        $from = $request->query('from');
        $to = $request->query('to');

        $filters = [
            'class_code_id' => $request->query('class_code_id'),
            'instructor_id' => $request->query('instructor_id'),
            'student_id' => $request->query('student_id'),
            'custodian_id' => $request->query('custodian_id'),
            'walk_in_person' => $request->query('walk_in_person'),
        ];

        if (!in_array($period, ['week', 'month', 'semester'])) {
            return response()->json(['error' => 'Invalid period. Use week, month, or semester.'], 400);
        }

        try {
            $range = $this->getPeriodRange($period, $from, $to);
            $report = $this->getReportData($range['start'], $range['end'], $period, $this->scopeToInstructor($filters, $user));
            return response()->json($report);
        } catch (\Exception $e) {
            Log::error('Failed to generate analytics report: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return response()->json(['error' => 'Failed to generate analytics report'], 500);
        }
    }

    /**
     * GET /api/reports/analytics/summary
     */
    public function getSummary(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, ['instructor', 'custodian', 'superadmin', 'admin'])) {
            return response()->json(['error' => 'Forbidden'], 403);
        }

        $period = $request->query('period', 'month');
        $from = $request->query('from');
        $to = $request->query('to');

        $filters = [
            'class_code_id' => $request->query('class_code_id'),
            'instructor_id' => $request->query('instructor_id'),
            'student_id' => $request->query('student_id'),
            'custodian_id' => $request->query('custodian_id'),
        ];

        try {
            $range = $this->getPeriodRange($period, $from, $to);
            $report = $this->getReportData($range['start'], $range['end'], $period, $this->scopeToInstructor($filters, $user));

            $summary = [
                'meta' => $report['meta'],
                'borrowRequests' => [
                    'borrowingAverages' => $report['borrowRequests']['borrowingAverages'],
                    'itemsBorrowed' => array_slice($report['borrowRequests']['itemsBorrowed'], 0, 6),
                    'statusBreakdown' => $report['borrowRequests']['statusBreakdown'],
                    'overdueCount' => $report['borrowRequests']['overdueCount']
                ],
                'lossAndDamage' => ['summary' => $report['lossAndDamage']['summary'], 'tracking' => []],
                'inventory' => ['summary' => $report['inventory']['summary'], 'requiredItems' => [], 'mostBorrowedItems' => [], 'itemsCurrentlyOut' => [], 'damageRateItems' => [], 'eomVariance' => [], 'varianceDrivers' => [], 'stockAlerts' => [], 'stockAdjustments' => [], 'donationRecords' => []],
                'replacement' => ['summary' => $report['replacement']['summary'], 'resolutionBreakdown' => [], 'avgResolutionDays' => 0, 'obligationsByCategory' => [], 'monthlyActivity' => [], 'donationTotals' => []],
                'studentRisk' => ['repeatOffenders' => [], 'highIncidentStudents' => [], 'overdueStudents' => [], 'trustScores' => []],
                'walkIns' => ['summary' => $report['walkIns']['summary'], 'transactions' => array_slice($report['walkIns']['transactions'], 0, 10)]
            ];

            return response()->json($summary);
        } catch (\Exception $e) {
            Log::error('Failed to generate analytics summary: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to generate summary'], 500);
        }
    }

    /**
     * GET /api/reports/analytics/stream
     */
    public function stream()
    {
        return new StreamedResponse(function () {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }

            echo "retry: 15000\n";
            echo "event: connected\n";
            echo "data: {}\n\n";
            flush();

            $hasMultipleWorkers = function_exists('pcntl_fork') && getenv('PHP_CLI_SERVER_WORKERS') && intval(getenv('PHP_CLI_SERVER_WORKERS')) > 1;
            if (php_sapi_name() !== 'cli-server' || $hasMultipleWorkers) {
                // Poll a cheap change signature; push an event the moment data changes.
                $signature = $this->changeSignature();
                $start = time();
                while (time() - $start < 30) {
                    sleep(4);
                    if (connection_aborted()) break;
                    $current = $this->changeSignature();
                    if ($current !== $signature) {
                        $signature = $current;
                        echo "event: analytics_change\n";
                        echo "data: {}\n\n";
                    } else {
                        echo ": keepalive\n\n";
                    }
                    flush();
                }
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * A cheap fingerprint of everything the analytics report depends on. When it
     * changes, clients know to refetch — used by both the SSE stream and the
     * lightweight polling fallback (which works on single-worker dev servers).
     */
    private function changeSignature(): string
    {
        $parts = [
            (string) BorrowRequest::max('updated_at'),
            (string) BorrowRequest::count(),
            (string) InventoryItem::max('updated_at'),
            (string) InventoryItem::count(),
            (string) InventoryActivityLog::max('timestamp'),
            (string) InventoryActivityLog::count(),
            (string) WalkInTransaction::max('updated_at'),
            (string) WalkInTransaction::count(),
            (string) ReplacementObligation::max('updated_at'),
            (string) ReplacementObligation::count(),
        ];
        return md5(implode('|', $parts));
    }

    /**
     * GET /api/reports/analytics/signature — cheap change fingerprint for polling.
     */
    public function signature()
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, ['instructor', 'custodian', 'superadmin', 'admin'])) {
            return response()->json(['error' => 'Forbidden'], 403);
        }
        return response()->json(['signature' => $this->changeSignature()]);
    }

    /**
     * GET /api/reports/analytics/export
     * 
     * Exports styled Excel Spreadsheet using Microsoft Excel XML (SpreadsheetML) format.
     * This supports styling (cell colors, borders, font weights) and multiple tabbed worksheets
     * without needing external zip/gd system PHP extensions.
     */
    public function export(Request $request)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->role, ['instructor', 'custodian', 'superadmin', 'admin'])) {
            return response('Forbidden', 403);
        }

        $period = $request->query('period', 'month');
        $from = $request->query('from');
        $to = $request->query('to');

        $filters = [
            'class_code_id' => $request->query('class_code_id'),
            'instructor_id' => $request->query('instructor_id'),
            'student_id' => $request->query('student_id'),
            'custodian_id' => $request->query('custodian_id'),
            'walk_in_person' => $request->query('walk_in_person'),
        ];

        // Which worksheets to include. Empty ⇒ include everything (back-compat).
        $sections = array_values(array_filter((array) $request->query('sections', [])));

        try {
            $range = $this->getPeriodRange($period, $from, $to);
            $report = $this->getReportData($range['start'], $range['end'], $period, $this->scopeToInstructor($filters, $user));

            // Build CSV payload (single flat file; sections stacked as labeled blocks).
            $csv = $this->generateCsv($report, $range['label'], $user, $sections);

            $filename = 'chtm-cooks-analytics-' . strtolower(str_replace(' ', '-', $range['label'])) . '-' . date('Y-m-d') . '.csv';

            return response($csv, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
                'Cache-Control' => 'no-store'
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to generate export file: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            return response('Failed to generate export file: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Build a clean CSV using fputcsv (same style as the inventory export):
     * plain header row + data rows, minimal quoting. When a single section is
     * selected the file is just that one clean table; with several sections each
     * table is introduced by a short title row and separated by a blank line.
     */
    private function generateCsv(array $report, string $rangeLabel, User $user, array $sections = []): string
    {
        $want = fn(string $id): bool => empty($sections) || in_array($id, $sections, true);
        $fmtStatus = fn($s): string => $s ? self::statusLabel($s) : '';
        $fmtDate = function ($d, $withTime = true): string {
            if (!$d) return '';
            try { return Carbon::parse($d)->format($withTime ? 'M j, Y H:i' : 'M j, Y'); }
            catch (\Exception $e) { return (string) $d; }
        };

        $br = $report['borrowRequests'];
        $inv = $report['inventory'];

        // Assemble the requested tables as { title, header, rows } blocks.
        $blocks = [];

        if ($want('overview')) {
            $totalReqs = count($br['itemEntries']);
            $totalReturned = count(array_filter($br['itemEntries'], fn($e) => $e['requestStatus'] === 'returned'));
            $retRate = $totalReqs > 0 ? round(($totalReturned / $totalReqs) * 100) : 0;
            $ovRows = [
                ['Total request entries', $totalReqs],
                ['Return rate (%)', $retRate],
                ['Overdue items', $br['overdueCount']],
                ['Avg items / request', $br['borrowingAverages']['avgItemsPerRequest'] ?? 0],
                ['Avg quantity / request', $br['borrowingAverages']['avgQuantityPerRequest'] ?? 0],
            ];
            foreach ($br['statusBreakdown'] as $sb) {
                $ovRows[] = ['Status: ' . $fmtStatus($sb['status']), $sb['count']];
            }
            $blocks[] = ['title' => 'Overview', 'header' => ['Metric', 'Value'], 'rows' => $ovRows];
        }

        if ($want('borrowing')) {
            $rows = [];
            foreach ($br['itemEntries'] as $e) {
                $rows[] = [$e['name'], $e['category'], $e['studentName'], $e['studentEmail'], $e['quantity'], $fmtDate($e['requestDate']), $fmtStatus($e['requestStatus'])];
            }
            $blocks[] = ['title' => 'Borrowing', 'header' => ['Item', 'Category', 'Borrower', 'Email', 'Quantity', 'Date', 'Status'], 'rows' => $rows];
        }

        if ($want('inventory')) {
            $rows = [];
            foreach ($inv['eomVariance'] as $i) {
                $rows[] = [$i['name'], $i['category'], $i['quantity'], $i['eomCount'], $i['variance']];
            }
            $blocks[] = ['title' => 'Inventory Variance', 'header' => ['Item', 'Category', 'Current Count', 'EOM Count', 'Variance'], 'rows' => $rows];

            if (!empty($inv['stockAdjustments'])) {
                $adjRows = [];
                foreach ($inv['stockAdjustments'] as $a) {
                    $type = ($a['quantity'] ?? 0) > 0 ? 'Restock' : 'Loss/Damage';
                    $adjRows[] = [$a['itemName'], $type, $a['quantity'], $a['purpose'] ?? '', $a['notes'] ?? '', $fmtDate($a['createdAt'] ?? $a['date'] ?? null, false)];
                }
                $blocks[] = ['title' => 'Count Adjustments', 'header' => ['Item', 'Type', 'Quantity', 'Reason', 'Notes', 'Date'], 'rows' => $adjRows];
            }
        }

        if ($want('students')) {
            $rows = [];
            foreach ($report['studentRisk']['trustScores'] as $s) {
                $rows[] = [$s['studentName'], $s['studentEmail'], $s['trustScore'], $s['trustTierLabel'], $s['requestsTotal'], $s['requestsReturned'], $s['activeObligations']];
            }
            $blocks[] = ['title' => 'Student Risk', 'header' => ['Student', 'Email', 'Trust Score', 'Tier', 'Requests', 'Returned', 'Active Obligations'], 'rows' => $rows];
        }

        if ($want('walk-in')) {
            $rows = [];
            foreach ($report['walkIns']['transactions'] as $t) {
                $items = implode('; ', array_map(fn($it) => $it['name'] . ' x' . $it['quantity'], $t['items']));
                $status = $t['status'] === 'borrowed' ? 'Out' : ($t['status'] === 'returned' ? 'Returned' : 'Issue');
                $rows[] = [$t['id'], $t['studentName'], $t['classCode'], $items, $fmtDate($t['borrowDate']), $fmtDate($t['returnDate'], false), $status];
            }
            $blocks[] = ['title' => 'Walk-in Transactions', 'header' => ['Reference', 'Borrower', 'Class', 'Items', 'Borrowed', 'Due', 'Status'], 'rows' => $rows];
        }

        // Write with fputcsv for clean, standards-compliant quoting.
        $fh = fopen('php://temp', 'r+');
        $single = count($blocks) === 1;
        foreach ($blocks as $idx => $b) {
            if (!$single) {
                if ($idx > 0) fputcsv($fh, []);   // blank separator line
                fputcsv($fh, [$b['title']]);
            }
            fputcsv($fh, $b['header']);
            foreach ($b['rows'] as $r) {
                fputcsv($fh, $r);
            }
        }
        rewind($fh);
        $csv = stream_get_contents($fh);
        fclose($fh);

        // BOM keeps Excel on UTF-8 for accented names; harmless to other tools.
        return "\xEF\xBB\xBF" . $csv;
    }

    private function generateSpreadsheetML(array $report, string $rangeLabel, User $user, array $sections = []): string
    {
        // A worksheet is included when no explicit selection was made, or when its id was selected.
        $want = fn(string $id): bool => empty($sections) || in_array($id, $sections, true);

        $author = trim("{$user->first_name} {$user->last_name}");
        $created = date('Y-m-d\TH:i:s\Z');

        // Styles sheet XML
        $styles = <<<XML
  <Styles>
    <Style ss:ID="Default" ss:Name="Normal">
      <Alignment ss:Vertical="Bottom"/>
      <Borders/>
      <Font ss:FontName="Calibri" x:Family="Swiss" ss:Size="11" ss:Color="#000000"/>
      <Interior/>
      <NumberFormat/>
      <Protection/>
    </Style>
    <Style ss:ID="Header">
      <Font ss:FontName="Calibri" ss:Bold="1" ss:Color="#FFFFFF" ss:Size="11"/>
      <Interior ss:Color="#be185d" ss:Pattern="Solid"/>
      <Alignment ss:Vertical="Center" ss:Horizontal="Left" ss:WrapText="1"/>
      <Borders>
        <Top ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Bottom ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Left ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Right ss:Style="Thin" ss:Color="#E5E7EB"/>
      </Borders>
    </Style>
    <Style ss:ID="SectionTitle">
      <Font ss:FontName="Calibri" ss:Bold="1" ss:Size="12" ss:Color="#be185d"/>
      <Interior ss:Color="#fce7f3" ss:Pattern="Solid"/>
      <Alignment ss:Vertical="Center" ss:Horizontal="Left"/>
      <Borders>
        <Top ss:Style="Medium" ss:Color="#be185d"/>
        <Bottom ss:Style="Thin" ss:Color="#E5E7EB"/>
      </Borders>
    </Style>
    <Style ss:ID="DataCell">
      <Font ss:FontName="Calibri" ss:Size="11" ss:Color="#111827"/>
      <Borders>
        <Top ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Bottom ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Left ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Right ss:Style="Thin" ss:Color="#E5E7EB"/>
      </Borders>
      <Alignment ss:Vertical="Center" ss:Horizontal="Left" ss:WrapText="1"/>
    </Style>
    <Style ss:ID="AltRow">
      <Font ss:FontName="Calibri" ss:Size="11" ss:Color="#111827"/>
      <Interior ss:Color="#F9FAFB" ss:Pattern="Solid"/>
      <Borders>
        <Top ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Bottom ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Left ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Right ss:Style="Thin" ss:Color="#E5E7EB"/>
      </Borders>
      <Alignment ss:Vertical="Center" ss:Horizontal="Left" ss:WrapText="1"/>
    </Style>
    <Style ss:ID="NumInteger" ss:Parent="DataCell">
      <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
      <NumberFormat ss:Format="#,##0"/>
    </Style>
    <Style ss:ID="NumIntegerAlt" ss:Parent="AltRow">
      <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
      <NumberFormat ss:Format="#,##0"/>
    </Style>
    <Style ss:ID="NumPercent" ss:Parent="DataCell">
      <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
      <NumberFormat ss:Format="0%"/>
    </Style>
    <Style ss:ID="NumPercentAlt" ss:Parent="AltRow">
      <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
      <NumberFormat ss:Format="0%"/>
    </Style>
    <Style ss:ID="NumDecimal" ss:Parent="DataCell">
      <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
      <NumberFormat ss:Format="#,##0.0"/>
    </Style>
    <Style ss:ID="NumDecimalAlt" ss:Parent="AltRow">
      <Alignment ss:Horizontal="Right" ss:Vertical="Center"/>
      <NumberFormat ss:Format="#,##0.0"/>
    </Style>
    <Style ss:ID="MetadataLabel">
      <Font ss:FontName="Calibri" ss:Bold="1" ss:Size="10" ss:Color="#be185d"/>
      <Interior ss:Color="#fdf2f8" ss:Pattern="Solid"/>
      <Borders>
        <Top ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Bottom ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Left ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Right ss:Style="Thin" ss:Color="#E5E7EB"/>
      </Borders>
      <Alignment ss:Horizontal="Left" ss:Vertical="Center"/>
    </Style>
    <Style ss:ID="MetadataValue">
      <Font ss:FontName="Calibri" ss:Size="10" ss:Color="#111827"/>
      <Borders>
        <Top ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Bottom ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Left ss:Style="Thin" ss:Color="#E5E7EB"/>
        <Right ss:Style="Thin" ss:Color="#E5E7EB"/>
      </Borders>
      <Alignment ss:Horizontal="Center" ss:Vertical="Center"/>
    </Style>
    <Style ss:ID="DocTitle">
      <Font ss:FontName="Calibri" ss:Bold="1" ss:Size="14" ss:Color="#111827"/>
      <Alignment ss:Horizontal="Center" ss:Vertical="Center" ss:WrapText="1"/>
    </Style>
  </Styles>
XML;

        // XML Header
        $out = <<<XML
<?xml version="1.0"?>
<?mso-application progid="Excel.Sheet"?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:o="urn:schemas-microsoft-com:office:office"
 xmlns:x="urn:schemas-microsoft-com:office:excel"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:html="http://www.w3.org/TR/REC-html40">
  <DocumentProperties xmlns="urn:schemas-microsoft-com:office:office">
    <Author>{$author}</Author>
    <Created>{$created}</Created>
    <LastSaved>{$created}</LastSaved>
    <Version>16.00</Version>
  </DocumentProperties>
  <ExcelWorkbook xmlns="urn:schemas-microsoft-com:office:excel">
    <WindowHeight>12435</WindowHeight>
    <WindowWidth>28035</WindowWidth>
    <WindowTopX>0</WindowTopX>
    <WindowTopY>0</WindowTopY>
    <ProtectStructure>False</ProtectStructure>
    <ProtectWindows>False</ProtectWindows>
  </ExcelWorkbook>
{$styles}
XML;

        // Metadata Header Table (Common to all tabs)
        $metaHeaderRows = function($titleName) use ($rangeLabel, $author, $report) {
            $exportDate = date('F j, Y');
            $filtersLabel = htmlspecialchars($report['meta']['filtersLabel'] ?? 'None');
            return <<<XML
      <Row ss:Height="6"/>
      <Row ss:Height="38">
        <Cell ss:Index="4" ss:MergeAcross="2" ss:StyleID="DocTitle"><Data ss:Type="String">COLLEGE OF HOSPITALITY AND TOURISM MANAGEMENT\nGORDON COLLEGE, OLONGAPO CITY</Data></Cell>
        <Cell ss:Index="7" ss:StyleID="MetadataLabel"><Data ss:Type="String">Date of Inventory</Data></Cell>
        <Cell ss:StyleID="MetadataValue"><Data ss:Type="String">{$exportDate}</Data></Cell>
      </Row>
      <Row ss:Height="22">
        <Cell ss:Index="7" ss:StyleID="MetadataLabel"><Data ss:Type="String">Date Range</Data></Cell>
        <Cell ss:StyleID="MetadataValue"><Data ss:Type="String">{$rangeLabel}</Data></Cell>
      </Row>
      <Row ss:Height="22">
        <Cell ss:Index="7" ss:StyleID="MetadataLabel"><Data ss:Type="String">Filters Applied</Data></Cell>
        <Cell ss:StyleID="MetadataValue"><Data ss:Type="String">{$filtersLabel}</Data></Cell>
      </Row>
      <Row ss:Height="22">
        <Cell ss:Index="7" ss:StyleID="MetadataLabel"><Data ss:Type="String">Counted by:</Data></Cell>
        <Cell ss:StyleID="MetadataValue"><Data ss:Type="String">{$author}</Data></Cell>
      </Row>
      <Row ss:Height="22">
        <Cell ss:Index="7" ss:StyleID="MetadataLabel"><Data ss:Type="String">Verified by:</Data></Cell>
        <Cell ss:StyleID="MetadataValue"><Data ss:Type="String"></Data></Cell>
      </Row>
      <Row ss:Height="12"/>
XML;
        };

        // Tab 1: Overview
        $br = $report['borrowRequests'];
        $ld = $report['lossAndDamage'];
        $inv = $report['inventory'];
        $sr = $report['studentRisk'];

        $totalReqs = count($br['itemEntries']);
        $totalReturned = count(array_filter($br['itemEntries'], fn($e) => $e['requestStatus'] === 'returned'));
        $retRate = $totalReqs > 0 ? round(($totalReturned / $totalReqs) * 100) : 0;

        if ($want('overview')) {
        $out .= "\n  <Worksheet ss:Name=\"Overview\">\n    <Table ss:DefaultColumnWidth=\"180\">\n";
        $out .= "      <Column ss:Width=\"180\" ss:Span=\"7\"/>\n";
        $out .= $metaHeaderRows('OVERVIEW');
        
        // Overview cards title
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">OVERVIEW SUMMARY METRICS</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Metric</Data></Cell>\n        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Value</Data></Cell>\n        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Context</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Metric</Data></Cell>\n        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Value</Data></Cell>\n        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Context</Data></Cell>\n";
        $out .= "      </Row>\n";
        $out .= "      <Row ss:Height=\"22\">\n";
        $out .= "        <Cell ss:StyleID=\"DataCell\"><Data ss:Type=\"String\">Total Requests</Data></Cell><Cell ss:StyleID=\"NumInteger\"><Data ss:Type=\"Number\">{$totalReqs}</Data></Cell><Cell ss:StyleID=\"DataCell\"><Data ss:Type=\"String\">Period Total</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"DataCell\"><Data ss:Type=\"String\">Return Rate</Data></Cell><Cell ss:StyleID=\"NumPercent\"><Data ss:Type=\"Number\">" . ($retRate/100) . "</Data></Cell><Cell ss:StyleID=\"DataCell\"><Data ss:Type=\"String\">Target: 90%</Data></Cell>\n";
        $out .= "      </Row>\n";
        $out .= "      <Row ss:Height=\"22\">\n";
        $out .= "        <Cell ss:StyleID=\"AltRow\"><Data ss:Type=\"String\">Overdue Items</Data></Cell><Cell ss:StyleID=\"NumIntegerAlt\"><Data ss:Type=\"Number\">{$br['overdueCount']}</Data></Cell><Cell ss:StyleID=\"AltRow\"><Data ss:Type=\"String\">Requires Attention</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"AltRow\"><Data ss:Type=\"String\">Loss/Damage (MTD) - Total</Data></Cell><Cell ss:StyleID=\"NumIntegerAlt\"><Data ss:Type=\"Number\">{$ld['summary']['mtdTotal']}</Data></Cell><Cell ss:StyleID=\"AltRow\"><Data ss:Type=\"String\">{$ld['summary']['mtdMissing']} missing, {$ld['summary']['mtdDamaged']} damaged</Data></Cell>\n";
        $out .= "      </Row>\n";
        $out .= "      <Row ss:Height=\"12\"/>\n";

        // Status breakdown
        if (count($br['statusBreakdown'])) {
            $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">BORROWING STATUS MIX</Data></Cell>\n      </Row>\n";
            $out .= "      <Row ss:Height=\"24\"><Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Status</Data></Cell><Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Count</Data></Cell></Row>\n";
            $idx = 0;
            foreach ($br['statusBreakdown'] as $sb) {
                $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
                $numStyle = ($idx % 2 === 1) ? 'NumIntegerAlt' : 'NumInteger';
                $label = self::statusLabel($sb['status']);
                $out .= "      <Row><Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$label}</Data></Cell><Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$sb['count']}</Data></Cell></Row>\n";
                $idx++;
            }
            $out .= "      <Row ss:Height=\"12\"/>\n";
        }

        // Top items
        if (count($br['itemsBorrowed'])) {
            $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">TOP BORROWED ITEMS</Data></Cell>\n      </Row>\n";
            $out .= "      <Row ss:Height=\"24\"><Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Item</Data></Cell><Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Quantity</Data></Cell></Row>\n";
            $idx = 0;
            foreach (array_slice($br['itemsBorrowed'], 0, 6) as $ib) {
                $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
                $numStyle = ($idx % 2 === 1) ? 'NumIntegerAlt' : 'NumInteger';
                $out .= "      <Row><Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$ib['name']}</Data></Cell><Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$ib['totalQuantity']}</Data></Cell></Row>\n";
                $idx++;
            }
            $out .= "      <Row ss:Height=\"12\"/>\n";
        }
        $out .= "    </Table>\n  </Worksheet>\n";

        }

        // Tab 2: Borrowing Analytics
        if ($want('borrowing')) {
        $out .= "  <Worksheet ss:Name=\"Borrowing Analytics\">\n    <Table ss:DefaultColumnWidth=\"150\">\n";
        $out .= "      <Column ss:Width=\"150\" ss:Span=\"7\"/>\n";
        $out .= $metaHeaderRows('BORROWING');
        
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">BORROWED ITEMS HISTORY</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Item Name</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Category</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Borrower</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Qty</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Date</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Status</Data></Cell>\n";
        $out .= "      </Row>\n";

        $idx = 0;
        foreach ($br['itemEntries'] as $entry) {
            $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
            $numStyle = ($idx % 2 === 1) ? 'NumIntegerAlt' : 'NumInteger';
            $date = Carbon::parse($entry['requestDate'])->format('M j, Y H:i');
            $status = self::statusLabel($entry['requestStatus']);
            $out .= "      <Row>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($entry['name']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($entry['category']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($entry['studentName']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$entry['quantity']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$date}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$status}</Data></Cell>\n";
            $out .= "      </Row>\n";
            $idx++;
        }
        $out .= "    </Table>\n  </Worksheet>\n";

        }

        // Tab 3: Loss & Damage
        if ($want('loss-damage')) {
        $out .= "  <Worksheet ss:Name=\"Loss &amp; Damage\">\n    <Table ss:DefaultColumnWidth=\"150\">\n";
        $out .= "      <Column ss:Width=\"150\" ss:Span=\"7\"/>\n";
        $out .= $metaHeaderRows('LOSS_DAMAGE');
        
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">LOSS &amp; DAMAGE INCIDENTS LOG</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Type</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Item Name</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Student Name</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Qty Awaiting</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Qty Replaced</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Incident Date</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Status</Data></Cell>\n";
        $out .= "      </Row>\n";

        $idx = 0;
        foreach ($ld['tracking'] as $t) {
            $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
            $numStyle = ($idx % 2 === 1) ? 'NumIntegerAlt' : 'NumInteger';
            $date = Carbon::parse($t['incidentDate'])->format('M j, Y');
            $out .= "      <Row>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . strtoupper($t['type']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($t['itemName']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($t['studentName']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">" . ($t['amount'] - $t['amountPaid']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$t['amountPaid']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$date}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . ucwords($t['status']) . "</Data></Cell>\n";
            $out .= "      </Row>\n";
            $idx++;
        }
        $out .= "    </Table>\n  </Worksheet>\n";

        }

        // Tab 4: Inventory
        if ($want('inventory')) {
        $out .= "  <Worksheet ss:Name=\"Inventory\">\n    <Table ss:DefaultColumnWidth=\"150\">\n";
        $out .= "      <Column ss:Width=\"150\" ss:Span=\"7\"/>\n";
        $out .= $metaHeaderRows('INVENTORY');
        
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">INVENTORY STOCK LEVEL SUMMARY</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Item Name</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Category</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Current Stock</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Donations</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">EOM Target</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Variance</Data></Cell>\n";
        $out .= "      </Row>\n";

        $idx = 0;
        foreach ($inv['requiredItems'] as $i) {
            $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
            $numStyle = ($idx % 2 === 1) ? 'NumIntegerAlt' : 'NumInteger';
            $out .= "      <Row>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($i['name']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($i['category']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$i['quantity']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$i['donations']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$i['eomCount']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$i['variance']}</Data></Cell>\n";
            $out .= "      </Row>\n";
            $idx++;
        }
        $out .= "    </Table>\n  </Worksheet>\n";

        }

        // Tab 5: Student Risk
        if ($want('students')) {
        $out .= "  <Worksheet ss:Name=\"Student Risk\">\n    <Table ss:DefaultColumnWidth=\"150\">\n";
        $out .= "      <Column ss:Width=\"150\" ss:Span=\"7\"/>\n";
        $out .= $metaHeaderRows('STUDENT_RISK');
        
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">STUDENT TRUST PROFILE RATING</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Student Name</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Email</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Trust Score</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Trust Tier</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Total Requests</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Returned Count</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Active Obligations</Data></Cell>\n";
        $out .= "      </Row>\n";

        $idx = 0;
        foreach ($sr['trustScores'] as $s) {
            $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
            $numStyle = ($idx % 2 === 1) ? 'NumIntegerAlt' : 'NumInteger';
            $out .= "      <Row>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($s['studentName']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($s['studentEmail']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$s['trustScore']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$s['trustTierLabel']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$s['requestsTotal']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$s['requestsReturned']}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$numStyle}\"><Data ss:Type=\"Number\">{$s['activeObligations']}</Data></Cell>\n";
            $out .= "      </Row>\n";
            $idx++;
        }
        $out .= "    </Table>\n  </Worksheet>\n";

        }

        // Tab 6: Walk-in Transactions
        if ($want('walk-in')) {
        $wi = $report['walkIns'];
        $out .= "  <Worksheet ss:Name=\"Walk-in Transactions\">\n    <Table ss:DefaultColumnWidth=\"150\">\n";
        $out .= "      <Column ss:Width=\"150\" ss:Span=\"7\"/>\n";
        $out .= $metaHeaderRows('WALK_IN');

        // Summary strip
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">WALK-IN TRANSACTIONS SUMMARY</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Total</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Currently Out</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Returned</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Issues</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Items Out</Data></Cell>\n";
        $out .= "      </Row>\n";
        $out .= "      <Row ss:Height=\"22\">\n";
        $out .= "        <Cell ss:StyleID=\"NumInteger\"><Data ss:Type=\"Number\">{$wi['summary']['total']}</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"NumInteger\"><Data ss:Type=\"Number\">{$wi['summary']['out']}</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"NumInteger\"><Data ss:Type=\"Number\">{$wi['summary']['returned']}</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"NumInteger\"><Data ss:Type=\"Number\">{$wi['summary']['issues']}</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"NumInteger\"><Data ss:Type=\"Number\">{$wi['summary']['itemsOut']}</Data></Cell>\n";
        $out .= "      </Row>\n";
        $out .= "      <Row ss:Height=\"12\"/>\n";

        // Transactions log
        $out .= "      <Row ss:Height=\"24\" ss:StyleID=\"SectionTitle\">\n        <Cell ss:MergeAcross=\"7\"><Data ss:Type=\"String\">WALK-IN TRANSACTIONS LOG</Data></Cell>\n      </Row>\n";
        $out .= "      <Row ss:Height=\"24\">\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Reference</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Borrower</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Class</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Items</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Borrowed</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Due</Data></Cell>\n";
        $out .= "        <Cell ss:StyleID=\"Header\"><Data ss:Type=\"String\">Status</Data></Cell>\n";
        $out .= "      </Row>\n";

        $idx = 0;
        foreach ($wi['transactions'] as $t) {
            $style = ($idx % 2 === 1) ? 'AltRow' : 'DataCell';
            $itemsStr = implode(', ', array_map(fn($it) => $it['name'] . ' x' . $it['quantity'], $t['items']));
            $borrowed = $t['borrowDate'] ? Carbon::parse($t['borrowDate'])->format('M j, Y H:i') : '';
            $due = $t['returnDate'] ? Carbon::parse($t['returnDate'])->format('M j, Y') : '';
            $status = $t['status'] === 'borrowed' ? 'Out' : ($t['status'] === 'returned' ? 'Returned' : 'Issue');
            $out .= "      <Row>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($t['id']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($t['studentName']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($t['classCode']) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">" . htmlspecialchars($itemsStr) . "</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$borrowed}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$due}</Data></Cell>\n";
            $out .= "        <Cell ss:StyleID=\"{$style}\"><Data ss:Type=\"String\">{$status}</Data></Cell>\n";
            $out .= "      </Row>\n";
            $idx++;
        }
        $out .= "    </Table>\n  </Worksheet>\n";
        }

        $out .= "\n</Workbook>\n";
        return $out;
    }
}

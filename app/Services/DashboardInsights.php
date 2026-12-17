<?php

namespace App\Services;

use App\Models\BorrowRequest;
use App\Models\BorrowRequestItem;
use App\Models\InventoryItem;
use App\Models\ReplacementObligation;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The live figures behind the staff dashboard cards, computed in PHP from small
 * reads so they work the same on MySQL, PostgreSQL and SQLite.
 *
 * Everything here is "right now" (or a recent window ending now), never a
 * reporting period, so it always agrees with the requests and inventory pages.
 */
class DashboardInsights
{
    /** Rows sent per list; totals are always exact. */
    private const LIST_LIMIT = 6;

    /** School days on the borrowing chart (and as many again for comparison). */
    private const TREND_DAYS = 30;

    /** Days of history behind each number card's small line. */
    private const KPI_DAYS = 14;

    public function __construct(private Carbon $now)
    {
    }

    // ── Requests that need the custodian ─────────────────────────────────

    /**
     * Four kinds, most urgent first: overdue returns, handed-back equipment to
     * check, approved requests to prepare, and prepared requests to hand over.
     */
    public function tasks(): array
    {
        $now = $this->now;
        $kinds = [
            'overdue' => BorrowRequest::overdue($now)->orderBy('return_date', 'asc'),
            'check' => BorrowRequest::where('status', 'pending_return')->orderBy('updated_at', 'asc'),
            'prepare' => BorrowRequest::where('status', 'approved_instructor')->orderBy('borrow_date', 'asc'),
            'pickup' => BorrowRequest::where('status', 'ready_for_pickup')->orderBy('borrow_date', 'asc'),
        ];

        $out = ['counts' => [], 'rows' => []];
        foreach ($kinds as $kind => $query) {
            $out['counts'][$kind] = (clone $query)->count();
            $out['rows'][$kind] = $query
                ->with(['student', 'classCode'])
                ->withSum('items as pieces', 'quantity')
                ->limit(self::LIST_LIMIT)
                ->get()
                ->map(fn (BorrowRequest $r) => $this->requestRow($r, $kind))
                ->values()
                ->all();
        }
        return $out;
    }

    private function requestRow(BorrowRequest $r, string $kind): array
    {
        return [
            'id' => (string) $r->id,
            'kind' => $kind,
            'status' => $r->status,
            'studentId' => $r->student_id ? (string) $r->student_id : null,
            'studentName' => $r->student ? trim($r->student->first_name . ' ' . $r->student->last_name) : null,
            'studentPhotoUrl' => $r->student?->profile_photo_url,
            'classLabel' => $this->classLabel($r),
            'pieces' => (int) ($r->pieces ?? 0),
            'borrowDate' => $r->borrow_date?->toIso8601String(),
            'returnDate' => $r->return_date?->toIso8601String(),
            'daysOverdue' => $kind === 'overdue' && $r->return_date
                ? max(1, (int) ceil($r->return_date->diffInSeconds($this->now) / 86400))
                : 0,
        ];
    }

    private function classLabel(BorrowRequest $r): ?string
    {
        $c = $r->classCode;
        if (!$c) return null;
        $course = trim((string) ($c->course_code ?? ''));
        $section = trim((string) ($c->section ?? ''));
        if ($course === '') return $c->code ?: null;
        return $section !== '' ? "{$course} - {$section}" : $course;
    }

    // ── Students to watch ─────────────────────────────────────────────────

    /**
     * Students who are overdue now, owe a replacement, or returned late often
     * (three or more late returns in the last 120 days).
     */
    public function students(): array
    {
        $byStudent = [];
        $touch = function ($user, string $id) use (&$byStudent) {
            if (!isset($byStudent[$id])) {
                $byStudent[$id] = [
                    'studentId' => $id,
                    'studentName' => $user ? trim($user->first_name . ' ' . $user->last_name) : 'Student',
                    'studentPhotoUrl' => $user?->profile_photo_url,
                    'studentNumber' => $user?->student_number,
                    'overdueDays' => 0,
                    'overduePieces' => 0,
                    'owes' => 0,
                    'owesItem' => null,
                    'lateTimes' => 0,
                ];
            }
            return $id;
        };

        BorrowRequest::overdue($this->now)->with('student')->withSum('items as pieces', 'quantity')->get()
            ->each(function (BorrowRequest $r) use (&$byStudent, $touch) {
                if (!$r->student_id) return;
                $id = $touch($r->student, (string) $r->student_id);
                $days = $r->return_date ? max(1, (int) ceil($r->return_date->diffInSeconds($this->now) / 86400)) : 0;
                $byStudent[$id]['overdueDays'] = max($byStudent[$id]['overdueDays'], $days);
                $byStudent[$id]['overduePieces'] += (int) ($r->pieces ?? 0);
            });

        ReplacementObligation::where('status', 'pending')->with('student')->get()
            ->each(function ($o) use (&$byStudent, $touch) {
                if (!$o->student_id) return;
                $id = $touch($o->student, (string) $o->student_id);
                $byStudent[$id]['owes'] += max(1, (int) $o->quantity);
                $byStudent[$id]['owesItem'] ??= $o->item_name;
            });

        BorrowRequest::query()
            ->whereNotNull('returned_at')->whereNotNull('return_date')
            ->where('returned_at', '>=', $this->now->copy()->subDays(120))
            ->with('student')
            ->get(['id', 'student_id', 'returned_at', 'return_date'])
            ->filter(fn ($r) => $r->returned_at->gt($r->return_date))
            ->groupBy('student_id')
            ->each(function (Collection $rows, $sid) use (&$byStudent, $touch) {
                if (!$sid || $rows->count() < 3) return;
                $id = $touch($rows->first()->student, (string) $sid);
                $byStudent[$id]['lateTimes'] = $rows->count();
            });

        $rows = collect($byStudent)->values()->sortByDesc(fn ($s) => [
            $s['overdueDays'] > 0 ? 1 : 0, $s['overdueDays'], $s['owes'], $s['lateTimes'],
        ])->values();

        $settled = ReplacementObligation::query()
            ->whereNotNull('resolution_date')
            ->where('resolution_date', '>=', $this->now->copy()->subDays(90))
            ->get(['created_at', 'resolution_date'])
            ->map(fn ($o) => $o->created_at ? $o->created_at->diffInSeconds($o->resolution_date) / 86400 : null)
            ->filter(fn ($d) => $d !== null);

        return [
            'counts' => [
                'all' => $rows->count(),
                'overdue' => $rows->where('overdueDays', '>', 0)->count(),
                'replace' => $rows->where('owes', '>', 0)->count(),
                'late' => $rows->where('lateTimes', '>', 0)->count(),
            ],
            'rows' => $rows->take(30)->all(),
            'avgDaysToSettle' => $settled->count() ? round($settled->avg(), 1) : null,
        ];
    }

    // ── Equipment ─────────────────────────────────────────────────────────

    /** Equipment with none on the shelf or at/below its reorder level. */
    public function stockRows(): array
    {
        $items = InventoryItem::where('archived', false)->whereNotNull('reorder_level')
            ->get(['id', 'name', 'category', 'specification', 'picture', 'quantity', 'donations', 'reorder_level']);
        $out = AvailabilityService::currentlyOut($items->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $items->map(function ($item) use ($out) {
            $shelf = max(0, (int) $item->quantity) + max(0, (int) $item->donations);
            $owned = $shelf + ($out[$item->id] ?? 0);
            $level = StockLedger::level($shelf, $owned, (int) $item->reorder_level);
            return $level === 'out' || $level === 'low' ? [
                'id' => (string) $item->id,
                'name' => $item->name,
                'category' => $item->category,
                'specification' => $item->specification,
                'picture' => $item->picture,
                'onShelf' => $shelf,
                'owned' => $owned,
                'reorderLevel' => (int) $item->reorder_level,
                'level' => $level,
            ] : null;
        })->filter()->sortBy(fn ($r) => [$r['level'] === 'out' ? 0 : 1, $r['onShelf'], $r['name']])->values()->take(40)->all();
    }

    /**
     * Equipment out with students right now (requests and walk-ins), most of
     * the shelf out first, with who has it.
     */
    public function equipmentOut(): array
    {
        $now = $this->now;
        $lines = BorrowRequestItem::query()
            ->whereHas('borrowRequest', fn ($q) => $q->whereIn('status', BorrowRequest::OUT_STATUSES))
            ->with(['borrowRequest:id,student_id,return_date,status', 'borrowRequest.student'])
            ->get(['id', 'borrow_request_id', 'item_id', 'name', 'quantity'])
            ->map(fn ($l) => [
                'itemId' => $l->item_id ? (string) $l->item_id : null,
                'name' => $l->name,
                'qty' => (int) $l->quantity,
                'late' => $l->borrowRequest?->return_date && $l->borrowRequest->return_date->lt($now),
                'who' => $l->borrowRequest?->student_id ? (string) $l->borrowRequest->student_id : null,
                'whoName' => $l->borrowRequest?->student ? trim($l->borrowRequest->student->first_name . ' ' . $l->borrowRequest->student->last_name) : null,
                'whoPhoto' => $l->borrowRequest?->student?->profile_photo_url,
            ]);

        if (Schema::hasTable('walk_in_transactions')) {
            $walk = DB::table('walk_in_transaction_items as i')
                ->join('walk_in_transactions as t', 't.id', '=', 'i.walk_in_transaction_id')
                ->where('t.status', 'borrowed')
                ->get(['i.item_id', 'i.name', 'i.quantity', 't.return_date', 't.student_id', 't.student_name'])
                ->map(fn ($l) => [
                    'itemId' => $l->item_id ? (string) $l->item_id : null,
                    'name' => $l->name,
                    'qty' => (int) $l->quantity,
                    'late' => $l->return_date && Carbon::parse($l->return_date)->lt($now),
                    'who' => $l->student_id ? (string) $l->student_id : 'walk:' . $l->student_name,
                    'whoName' => $l->student_name,
                    'whoPhoto' => null,
                ]);
            $lines = $lines->concat($walk);
        }

        $ids = $lines->pluck('itemId')->filter()->unique()->map(fn ($id) => (int) $id)->all();
        $items = InventoryItem::whereIn('id', $ids)->get(['id', 'category', 'picture', 'quantity', 'donations'])->keyBy('id');

        $rows = $lines->groupBy(fn ($l) => $l['itemId'] ?? 'n:' . $l['name'])->map(function (Collection $g) use ($items) {
            $first = $g->first();
            $item = $first['itemId'] ? $items->get((int) $first['itemId']) : null;
            $out = $g->sum('qty');
            $shelf = $item ? max(0, (int) $item->quantity) + max(0, (int) $item->donations) : 0;
            $people = $g->filter(fn ($l) => $l['who'])->unique('who')->values();
            return [
                'id' => $first['itemId'],
                'name' => $first['name'],
                'category' => $item?->category,
                'picture' => $item?->picture,
                'out' => $out,
                'owned' => $shelf + $out,
                'overdue' => $g->where('late', true)->sum('qty'),
                'studentCount' => $people->count(),
                'students' => $people->take(3)->map(fn ($l) => ['name' => $l['whoName'], 'photoUrl' => $l['whoPhoto']])->all(),
            ];
        })->sortByDesc(fn ($r) => [$r['owned'] ? $r['out'] / $r['owned'] : 0, $r['out']])->values();

        return [
            'pieces' => $lines->sum('qty'),
            'students' => $lines->pluck('who')->filter()->unique()->count(),
            'overdueItems' => $rows->where('overdue', '>', 0)->count(),
            'rows' => $rows->take(30)->all(),
        ];
    }

    /** Pieces borrowed this month and last month, by equipment (top 5 each). */
    public function mostBorrowed(): array
    {
        $start = $this->now->copy()->startOfMonth()->subMonths(2);
        $lines = $this->borrowedLines($start);
        $month = fn (int $back) => $this->now->copy()->startOfMonth()->subMonths($back)->format('Y-m');

        $ranked = function (string $ym, string $prevYm) use ($lines) {
            $prev = $lines->where('ym', $prevYm)->groupBy('key')->map->sum('qty');
            return $lines->where('ym', $ym)->groupBy('key')->map(fn (Collection $g, $key) => [
                'id' => $g->first()['itemId'],
                'name' => $g->first()['name'],
                'category' => $g->first()['category'],
                'pieces' => $g->sum('qty'),
                'change' => $g->sum('qty') - (int) ($prev[$key] ?? 0),
            ])->sortByDesc('pieces')->values()->take(5)->all();
        };

        $result = [
            'thisMonth' => $ranked($month(0), $month(1)),
            'lastMonth' => $ranked($month(1), $month(2)),
        ];

        $ids = collect($result)->flatten(1)->pluck('id')->filter()->unique()->map(fn ($id) => (int) $id)->all();
        $pictures = InventoryItem::whereIn('id', $ids)->pluck('picture', 'id');
        foreach ($result as &$list) {
            foreach ($list as &$row) $row['picture'] = $row['id'] ? ($pictures[(int) $row['id']] ?? null) : null;
        }
        return $result;
    }

    /** Pieces lent per school day: the last 30 and the 30 before. */
    public function trend(): array
    {
        $days = [];
        $d = $this->now->copy()->startOfDay();
        while (count($days) < self::TREND_DAYS * 2) {
            if (!$d->isWeekend()) array_unshift($days, $d->format('Y-m-d'));
            $d->subDay();
        }
        $perDay = $this->borrowedLines(Carbon::parse($days[0]))->groupBy('day')->map->sum('qty');
        $series = array_map(fn ($day) => ['date' => $day, 'pieces' => (int) ($perDay[$day] ?? 0)], $days);

        return [
            'current' => array_slice($series, self::TREND_DAYS),
            'previous' => array_slice($series, 0, self::TREND_DAYS),
        ];
    }

    /** Request lines and walk-in lines handed out since $from, one row per line. */
    private function borrowedLines(Carbon $from): Collection
    {
        $lines = BorrowRequestItem::query()
            ->join('borrow_requests as r', 'r.id', '=', 'borrow_request_items.borrow_request_id')
            ->whereNotNull('r.picked_up_at')
            ->where('r.picked_up_at', '>=', $from)
            ->get(['borrow_request_items.item_id', 'borrow_request_items.name', 'borrow_request_items.category', 'borrow_request_items.quantity', 'r.picked_up_at as at'])
            ->map(fn ($l) => $this->line($l->item_id, $l->name, $l->category, $l->quantity, $l->at));

        if (Schema::hasTable('walk_in_transactions')) {
            $walk = DB::table('walk_in_transaction_items as i')
                ->join('walk_in_transactions as t', 't.id', '=', 'i.walk_in_transaction_id')
                ->where('t.created_at', '>=', $from)
                ->get(['i.item_id', 'i.name', 'i.category', 'i.quantity', DB::raw('COALESCE(t.borrow_date, t.created_at) as at')])
                ->map(fn ($l) => $this->line($l->item_id, $l->name, $l->category, $l->quantity, $l->at));
            $lines = $lines->concat($walk);
        }
        return $lines;
    }

    private function line($itemId, $name, $category, $qty, $at): array
    {
        $when = Carbon::parse($at)->setTimezone($this->now->getTimezone());
        return [
            'itemId' => $itemId ? (string) $itemId : null,
            'key' => $itemId ? 'i' . $itemId : 'n' . mb_strtolower((string) $name),
            'name' => $name,
            'category' => $category,
            'qty' => (int) $qty,
            'day' => $when->format('Y-m-d'),
            'ym' => $when->format('Y-m'),
        ];
    }

    // ── Number cards: the last 14 days at the end of each day ───────────

    /**
     * Rebuilt from the request timestamps, so the small lines are real counts.
     * The last point is replaced by the live figure by the caller.
     */
    public function kpiHistory(): array
    {
        $start = $this->now->copy()->startOfDay()->subDays(self::KPI_DAYS - 1);
        $reqs = BorrowRequest::query()
            ->where(fn ($q) => $q->where('created_at', '>=', $start->copy()->subDays(120))
                ->orWhereNotIn('status', ['returned', 'rejected', 'cancelled', 'expired']))
            ->get(['id', 'status', 'created_at', 'approved_at', 'rejected_at', 'released_at', 'picked_up_at',
                'returned_at', 'return_date', 'cancelled_at', 'expired_at', 'missing_at']);
        $obligations = ReplacementObligation::query()
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('resolution_date', '>=', $start))
            ->get(['created_at', 'resolution_date', 'status']);

        $before = fn ($t, Carbon $end) => $t !== null && $t->lte($end);
        $after = fn ($t, Carbon $end) => $t === null || $t->gt($end);

        $series = ['underReview' => [], 'approved' => [], 'out' => [], 'overdue' => [], 'replacements' => []];
        for ($i = 0; $i < self::KPI_DAYS; $i++) {
            $end = $start->copy()->addDays($i)->endOfDay();
            $c = ['underReview' => 0, 'approved' => 0, 'out' => 0, 'overdue' => 0];
            foreach ($reqs as $r) {
                if (!$before($r->created_at, $end)) continue;
                $closed = $before($r->cancelled_at, $end) || $before($r->expired_at, $end) || $before($r->rejected_at, $end);
                if (!$closed && $after($r->approved_at, $end)) $c['underReview']++;
                if (!$closed && $before($r->approved_at, $end) && $after($r->released_at, $end) && $after($r->picked_up_at, $end)) $c['approved']++;
                if ($before($r->picked_up_at, $end) && $after($r->returned_at, $end) && $after($r->missing_at, $end)) {
                    $c['out']++;
                    if ($r->return_date && $r->return_date->lt($end)) $c['overdue']++;
                }
            }
            foreach ($c as $k => $v) $series[$k][] = $v;
            $series['replacements'][] = $obligations->filter(fn ($o) => $before($o->created_at, $end) && ($o->status === 'pending' ? true : $after($o->resolution_date, $end)))->count();
        }
        return $series;
    }

    /** Walk-ins not returned yet, for the menu badge. */
    public function walkInsOut(): int
    {
        return Schema::hasTable('walk_in_transactions')
            ? DB::table('walk_in_transactions')->where('status', 'borrowed')->count()
            : 0;
    }
}

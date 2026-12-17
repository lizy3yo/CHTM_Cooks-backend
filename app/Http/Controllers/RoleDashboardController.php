<?php

namespace App\Http\Controllers;

use App\Models\BorrowRequest;
use App\Models\BorrowRequestItem;
use App\Models\ClassCode;
use App\Models\InventoryItem;
use App\Models\ReplacementObligation;
use App\Models\User;
use App\Services\AvailabilityService;
use App\Services\SecurityAudit;
use App\Services\SecurityScan;
use App\Services\StudentStatisticsService;
use App\Services\SystemSettings;
use App\Services\UserSessions;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only figures for the superadmin, instructor and student dashboards that
 * no other endpoint provides (number-card trends, the charts, the "needs you"
 * lists). Everything is computed in PHP from small reads, so it behaves the same
 * on MySQL, PostgreSQL and SQLite.
 *
 * Scope:
 *  - superadmin: the whole system;
 *  - instructor: only requests assigned to them or from the classes they teach
 *    (the same rule as the request list), and only their own students;
 *  - student: only their own requests and replacements.
 */
class RoleDashboardController extends Controller
{
    /** Days of history behind each number card's small line. */
    private const KPI_DAYS = 14;

    /** School days on a trend chart (and as many again for comparison). */
    private const TREND_DAYS = 30;

    /** Rows sent per list; counts are always exact. */
    private const LIST_LIMIT = 6;

    private const OPEN = ['pending_instructor', 'pending_appeal', 'approved_instructor', 'ready_for_pickup', 'borrowed', 'pending_return'];

    // ── Superadmin ────────────────────────────────────────────────────────

    /** GET /api/dashboard/superadmin */
    public function superadmin()
    {
        try {
            $now = Carbon::now();
            $part = $this->part(...);

            return response()->json([
                'users' => $part(fn () => $this->saUsers($now)),
                'sessions' => $part(fn () => $this->saSessions($now)),
                'classes' => $part(fn () => $this->saClasses($now)),
                'requests' => $part(fn () => $this->saRequests($now)),
                'signIns' => $part(fn () => $this->saSignIns($now)),
                'tasks' => $part(fn () => $this->saTasks($now)),
                'security' => $part(fn () => $this->saSecurity($now)),
                'generatedAt' => $now->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to build superadmin dashboard: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to load the dashboard'], 500);
        }
    }

    private function saUsers(Carbon $now): array
    {
        $users = User::query()->get(['id', 'first_name', 'last_name', 'email', 'role', 'is_active', 'profile_photo_url', 'created_at']);
        $byRole = [];
        foreach (['student', 'instructor', 'custodian', 'admin', 'superadmin'] as $role) {
            $byRole[$role] = $users->where('role', $role)->count();
        }
        $history = [];
        foreach ($this->dayEnds($now) as $end) {
            $history[] = $users->filter(fn ($u) => $u->created_at === null || $u->created_at->lte($end))->count();
        }
        $row = fn ($u) => [
            'id' => (string) $u->id,
            'name' => trim($u->first_name . ' ' . $u->last_name),
            'email' => $u->email,
            'role' => $u->role,
            'photoUrl' => $u->profile_photo_url,
            'createdAt' => $u->created_at?->toIso8601String(),
        ];
        $newest = $users->sortByDesc(fn ($u) => [$u->created_at?->getTimestamp() ?? 0, $u->id])->values();
        return [
            'total' => $users->count(),
            'byRole' => $byRole,
            'inactive' => $users->where('is_active', false)->count(),
            'joinedThisMonth' => $users->filter(fn ($u) => $u->created_at && $u->created_at->gte($now->copy()->startOfMonth()))->count(),
            'history' => $history,
            'newest' => [
                'all' => $newest->take(5)->map($row)->values()->all(),
                'student' => $newest->where('role', 'student')->take(5)->map($row)->values()->all(),
                'instructor' => $newest->where('role', 'instructor')->take(5)->map($row)->values()->all(),
                'custodian' => $newest->where('role', 'custodian')->take(5)->map($row)->values()->all(),
            ],
        ];
    }

    private function saSessions(Carbon $now): array
    {
        $active = Schema::hasTable('user_sessions') ? UserSessions::active()->count() : 0;
        // The small line: people who signed in each day.
        $history = [];
        if (Schema::hasTable('auth_audit_events')) {
            $start = $now->copy()->startOfDay()->subDays(self::KPI_DAYS - 1);
            $byDay = DB::table('auth_audit_events')
                ->where('action', 'login')->where('occurred_at', '>=', $start)
                ->get(['user_id', 'occurred_at'])
                ->groupBy(fn ($r) => Carbon::parse($r->occurred_at)->setTimezone($now->getTimezone())->format('Y-m-d'))
                ->map(fn (Collection $g) => $g->pluck('user_id')->filter()->unique()->count());
            foreach ($this->dayEnds($now) as $end) $history[] = (int) ($byDay[$end->format('Y-m-d')] ?? 0);
            $history[count($history) - 1] = max($history[count($history) - 1], 0);
        }
        return ['active' => $active, 'history' => $history, 'idleTimeoutMinutes' => Schema::hasTable('user_sessions') ? UserSessions::idleTimeoutMinutes() : null];
    }

    private function saClasses(Carbon $now): array
    {
        $classes = ClassCode::query()->where('is_archived', false)->withCount('students')->get();
        $active = $classes->where('is_active', true);
        $students = DB::table('class_code_student')->whereIn('class_code_id', $active->pluck('id'))->distinct()->count('user_id');
        $history = [];
        foreach ($this->dayEnds($now) as $end) {
            $history[] = $active->filter(fn ($c) => $c->created_at === null || $c->created_at->lte($end))->count();
        }
        $filling = $active->filter(fn ($c) => (int) $c->max_enrollment > 0)
            ->sortByDesc(fn ($c) => [$c->students_count / max(1, (int) $c->max_enrollment), $c->students_count])
            ->take(5)
            ->map(fn ($c) => $this->classRow($c))
            ->values()->all();
        return [
            'active' => $active->count(),
            'studentsEnrolled' => $students,
            'avgPerClass' => $active->count() ? round($active->avg('students_count'), 1) : null,
            'history' => $history,
            'filling' => $filling,
        ];
    }

    private function saRequests(Carbon $now): array
    {
        $start = $now->copy()->startOfDay()->subDays(self::KPI_DAYS - 1);
        $since = $start->lt($now->copy()->startOfMonth()) ? $start : $now->copy()->startOfMonth();
        $created = BorrowRequest::query()->where('created_at', '>=', $since)->pluck('created_at');
        $perDay = $created->groupBy(fn ($t) => $t->copy()->setTimezone($now->getTimezone())->format('Y-m-d'))->map->count();
        $history = [];
        foreach ($this->dayEnds($now) as $end) $history[] = (int) ($perDay[$end->format('Y-m-d')] ?? 0);
        return [
            'thisMonth' => $created->filter(fn ($t) => $t->gte($now->copy()->startOfMonth()))->count(),
            'today' => (int) ($perDay[$now->format('Y-m-d')] ?? 0),
            'history' => $history,
        ];
    }

    /** Sign-ins per school day: the last 30 and the 30 before. */
    private function saSignIns(Carbon $now): array
    {
        $days = $this->schoolDays($now, self::TREND_DAYS * 2);
        $perDay = collect();
        if (Schema::hasTable('auth_audit_events')) {
            $perDay = DB::table('auth_audit_events')
                ->where('action', 'login')->where('occurred_at', '>=', Carbon::parse($days[0]))
                ->pluck('occurred_at')
                ->groupBy(fn ($t) => Carbon::parse($t)->setTimezone($now->getTimezone())->format('Y-m-d'))
                ->map->count();
        }
        $series = array_map(fn ($d) => ['date' => $d, 'value' => (int) ($perDay[$d] ?? 0)], $days);
        return ['current' => array_slice($series, self::TREND_DAYS), 'previous' => array_slice($series, 0, self::TREND_DAYS)];
    }

    /** What only a superadmin can settle: security, support tickets, people and classes. */
    private function saTasks(Carbon $now): array
    {
        $sec = collect();
        if (Schema::hasTable('failed_login_attempts')) {
            DB::table('failed_login_attempts')
                ->where('occurred_at', '>=', $now->copy()->subDay())
                ->get(['ip', 'email', 'occurred_at'])
                ->groupBy('ip')
                ->filter(fn (Collection $g, $ip) => $g->count() >= 10 && !SecurityAudit::isBlockedIp((string) $ip))
                ->sortByDesc(fn (Collection $g) => $g->count())
                ->each(function (Collection $g, $ip) use ($sec) {
                    $sec->push(['kind' => 'sec', 'type' => 'address', 'id' => (string) $ip, 'name' => (string) ($ip ?: 'unknown'),
                        'sub' => $g->count() . ' failed sign-ins in a day', 'detail' => $g->pluck('email')->filter()->unique()->count() . ' account(s) tried',
                        'at' => Carbon::parse($g->max('occurred_at'))->toIso8601String()]);
                });
            DB::table('failed_login_attempts')
                ->where('reason', '!=', 'too_many_attempts')
                ->where('occurred_at', '>=', $now->copy()->subMinutes(SecurityAudit::LOCKOUT_MINUTES))
                ->where('email', '!=', '')
                ->get(['email', 'occurred_at'])
                ->groupBy('email')
                ->filter(fn (Collection $g) => $g->count() >= SecurityAudit::MAX_FAILED_ATTEMPTS)
                ->each(function (Collection $g, $email) use ($sec) {
                    $sec->push(['kind' => 'sec', 'type' => 'locked', 'id' => (string) $email, 'name' => (string) $email,
                        'sub' => $g->count() . ' wrong passwords', 'detail' => 'account locked for now',
                        'at' => Carbon::parse($g->max('occurred_at'))->toIso8601String()]);
                });
        }

        $help = collect();
        if (Schema::hasTable('support_tickets')) {
            $tickets = DB::table('support_tickets as t')
                ->leftJoin('users as u', 'u.id', '=', 't.student_id')
                ->whereIn('t.status', ['open', 'in_progress'])
                ->orderByDesc(DB::raw('COALESCE(t.last_message_at, t.created_at)'))
                ->get(['t.id', 't.subject', 't.status', 't.owner_role', 't.unread_by_superadmin', 't.last_message_at', 't.created_at', 'u.first_name', 'u.last_name', 'u.profile_photo_url']);
            foreach ($tickets as $t) {
                $help->push(['kind' => 'help', 'type' => 'ticket', 'id' => (string) $t->id,
                    'name' => trim(($t->first_name ?? '') . ' ' . ($t->last_name ?? '')) ?: 'User',
                    'photoUrl' => $t->profile_photo_url, 'sub' => $t->subject, 'detail' => $t->status === 'in_progress' ? 'In progress' : 'Open ticket',
                    'unread' => (int) $t->unread_by_superadmin,
                    'at' => Carbon::parse($t->last_message_at ?? $t->created_at)->toIso8601String()]);
            }
        }

        $ppl = collect();
        $enrolled = DB::table('class_code_student as s')->join('class_codes as c', 'c.id', '=', 's.class_code_id')
            ->where('c.is_archived', false)->distinct()->pluck('s.user_id');
        $noClass = User::query()->where('role', 'student')->where('is_active', true)->whereNotIn('id', $enrolled)
            ->orderByDesc('created_at')->get(['id', 'first_name', 'last_name', 'year_level', 'block', 'profile_photo_url']);
        foreach ($noClass->take(self::LIST_LIMIT) as $u) {
            $ppl->push(['kind' => 'ppl', 'type' => 'no_class', 'id' => (string) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name),
                'photoUrl' => $u->profile_photo_url, 'sub' => trim(implode(' · ', array_filter([$u->year_level, $u->block ? 'Block ' . $u->block : null]))) ?: 'Student',
                'detail' => 'cannot borrow yet']);
        }
        $full = ClassCode::query()->where('is_archived', false)->where('is_active', true)->withCount('students')->get()
            ->filter(fn ($c) => (int) $c->max_enrollment > 0 && $c->students_count >= (int) $c->max_enrollment);
        foreach ($full as $c) {
            $ppl->push(['kind' => 'ppl', 'type' => 'full_class', 'id' => (string) $c->id, 'name' => $this->classLabel($c),
                'sub' => $c->course_name, 'detail' => "{$c->students_count} of {$c->max_enrollment} students"]);
        }
        $dormant = User::query()->whereIn('role', ['admin', 'custodian', 'instructor'])->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('last_login')->orWhere('last_login', '<', $now->copy()->subDays(90)))
            ->orderBy('last_login')->get(['id', 'first_name', 'last_name', 'role', 'last_login', 'profile_photo_url']);
        foreach ($dormant->take(self::LIST_LIMIT) as $u) {
            $ppl->push(['kind' => 'ppl', 'type' => 'dormant', 'id' => (string) $u->id, 'name' => trim($u->first_name . ' ' . $u->last_name),
                'photoUrl' => $u->profile_photo_url, 'sub' => ucfirst($u->role),
                'detail' => $u->last_login ? 'last sign-in ' . $u->last_login->format('M j, Y') : 'never signed in']);
        }

        return [
            'counts' => [
                'sec' => $sec->count(),
                'help' => $help->count(),
                'ppl' => $noClass->count() + $full->count() + $dormant->count(),
            ],
            'rows' => [
                'sec' => $sec->take(self::LIST_LIMIT)->values()->all(),
                'help' => $help->take(self::LIST_LIMIT)->values()->all(),
                'ppl' => $ppl->values()->all(),
            ],
            'studentsWithoutClass' => $noClass->count(),
        ];
    }

    private function saSecurity(Carbon $now): array
    {
        $report = SecurityScan::last();
        $checks = collect($report['checks'] ?? []);
        $order = ['high' => 0, 'medium' => 1, 'low' => 2];
        $blocked = SystemSettings::get(SystemSettings::SECURITY)['value']['blockedIPs'] ?? [];
        return [
            'ranAt' => $report['ranAt'] ?? null,
            'riskLevel' => $report['riskLevel'] ?? null,
            'passed' => $report['summary']['passed'] ?? null,
            'total' => $checks->count() ?: null,
            'findings' => $checks->where('status', '!=', 'pass')
                ->sortBy(fn ($c) => $order[$c['severity'] ?? 'low'] ?? 3)
                ->take(3)
                ->map(fn ($c) => ['title' => $c['title'], 'severity' => $c['severity'], 'detail' => $c['detail']])
                ->values()->all(),
            'blockedIps' => is_array($blocked) ? count($blocked) : 0,
            'failedSignIns24h' => Schema::hasTable('failed_login_attempts')
                ? DB::table('failed_login_attempts')->where('occurred_at', '>=', $now->copy()->subDay())->count()
                : 0,
        ];
    }

    // ── Instructor ────────────────────────────────────────────────────────

    /** GET /api/dashboard/instructor */
    public function instructor()
    {
        try {
            $now = Carbon::now();
            $user = auth()->user();
            $classIds = DB::table('class_code_instructor')->where('user_id', $user->id)->pluck('class_code_id')->map(fn ($id) => (int) $id)->all();
            // Same visibility as the request list: assigned to them, or from a class they teach.
            $scope = fn () => BorrowRequest::query()->where(fn ($q) => $q->where('instructor_id', $user->id)->orWhereIn('class_code_id', $classIds));
            $part = $this->part(...);

            $byStatus = $scope()->select('status', DB::raw('COUNT(*) as total'))->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n);
            $outLines = BorrowRequestItem::query()->whereHas('borrowRequest', fn ($q) => $q->whereIn('status', BorrowRequest::OUT_STATUSES)
                ->where(fn ($s) => $s->where('instructor_id', $user->id)->orWhereIn('class_code_id', $classIds)));

            $pipeline = [
                'waiting' => (int) (($byStatus['pending_instructor'] ?? 0) + ($byStatus['pending_appeal'] ?? 0)),
                'appeals' => (int) ($byStatus['pending_appeal'] ?? 0),
                'approved' => (int) ($byStatus['approved_instructor'] ?? 0),
                'ready' => (int) ($byStatus['ready_for_pickup'] ?? 0),
                'borrowed' => (int) ($byStatus['borrowed'] ?? 0),
                'pendingReturn' => (int) ($byStatus['pending_return'] ?? 0),
                'missing' => (int) ($byStatus['missing'] ?? 0),
                'overdue' => $scope()->overdue($now)->count(),
                'piecesOut' => (int) (clone $outLines)->sum('quantity'),
                'studentsOut' => $scope()->whereIn('status', BorrowRequest::OUT_STATUSES)->distinct()->count('student_id'),
            ];

            $classes = ClassCode::query()->whereIn('id', $classIds)->where('is_archived', false)->withCount('students')->orderBy('course_code')->orderBy('section')->get();
            $studentIds = DB::table('class_code_student')->whereIn('class_code_id', $classes->pluck('id'))->distinct()->pluck('user_id')->map(fn ($id) => (int) $id);

            $history = $part(fn () => $this->inHistory($scope, $now, $studentIds->count()));
            if ($history) {
                $live = ['waiting' => $pipeline['waiting'], 'preparing' => $pipeline['approved'] + $pipeline['ready'], 'out' => $pipeline['borrowed'] + $pipeline['pendingReturn'], 'overdue' => $pipeline['overdue']];
                foreach ($live as $k => $v) $history[$k][count($history[$k]) - 1] = $v;
            }

            return response()->json([
                'pipeline' => $pipeline,
                'students' => ['total' => $studentIds->count(), 'classes' => $classes->count()],
                'kpiHistory' => $history,
                'trend' => $part(fn () => $this->piecesTrend($scope, $now)),
                'tasks' => $part(fn () => $this->inTasks($scope, $now)),
                'watch' => $part(fn () => $this->inWatch($scope, $now)),
                'mostBorrowed' => $part(fn () => $this->inMostBorrowed($scope, $now)),
                'classes' => $part(fn () => $this->inClasses($classes, $scope)),
                'equipmentOut' => $part(fn () => $this->inEquipmentOut($scope, $now)),
                'semester' => $this->semester($now),
                'generatedAt' => $now->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to build instructor dashboard: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to load the dashboard'], 500);
        }
    }

    /** The last 14 days at the end of each day, rebuilt from request timestamps. */
    private function inHistory(\Closure $scope, Carbon $now, int $students): array
    {
        $start = $now->copy()->startOfDay()->subDays(self::KPI_DAYS - 1);
        $reqs = $scope()
            ->where(fn ($q) => $q->where('created_at', '>=', $start->copy()->subDays(120))
                ->orWhereNotIn('status', ['returned', 'rejected', 'cancelled', 'expired']))
            ->get(['id', 'status', 'created_at', 'approved_at', 'rejected_at', 'released_at', 'picked_up_at',
                'returned_at', 'return_date', 'cancelled_at', 'expired_at', 'missing_at', 'appealed_at']);
        $before = fn ($t, Carbon $end) => $t !== null && $t->lte($end);
        $after = fn ($t, Carbon $end) => $t === null || $t->gt($end);

        $series = ['waiting' => [], 'preparing' => [], 'out' => [], 'overdue' => [], 'students' => []];
        foreach ($this->dayEnds($now) as $end) {
            $c = ['waiting' => 0, 'preparing' => 0, 'out' => 0, 'overdue' => 0];
            foreach ($reqs as $r) {
                if (!$before($r->created_at, $end)) continue;
                $closed = $before($r->cancelled_at, $end) || $before($r->expired_at, $end)
                    || ($before($r->rejected_at, $end) && !($before($r->appealed_at, $end) && $r->appealed_at->gt($r->rejected_at)));
                if (!$closed && $after($r->approved_at, $end)) $c['waiting']++;
                if (!$closed && $before($r->approved_at, $end) && $after($r->picked_up_at, $end)) $c['preparing']++;
                if ($before($r->picked_up_at, $end) && $after($r->returned_at, $end) && $after($r->missing_at, $end)) {
                    $c['out']++;
                    if ($r->return_date && $r->return_date->lt($end)) $c['overdue']++;
                }
            }
            foreach ($c as $k => $v) $series[$k][] = $v;
            $series['students'][] = $students;
        }
        return $series;
    }

    /** Pieces picked up per school day by requests in scope: the last 30 and the 30 before. */
    private function piecesTrend(\Closure $scope, Carbon $now): array
    {
        $days = $this->schoolDays($now, self::TREND_DAYS * 2);
        $ids = $scope()->whereNotNull('picked_up_at')->where('picked_up_at', '>=', Carbon::parse($days[0]))->pluck('picked_up_at', 'id');
        $perDay = [];
        if ($ids->isNotEmpty()) {
            $qty = BorrowRequestItem::query()->whereIn('borrow_request_id', $ids->keys())->get(['borrow_request_id', 'quantity']);
            foreach ($qty as $l) {
                $day = $ids[$l->borrow_request_id]->copy()->setTimezone($now->getTimezone())->format('Y-m-d');
                $perDay[$day] = ($perDay[$day] ?? 0) + (int) $l->quantity;
            }
        }
        $series = array_map(fn ($d) => ['date' => $d, 'value' => (int) ($perDay[$d] ?? 0)], $days);
        return ['current' => array_slice($series, self::TREND_DAYS), 'previous' => array_slice($series, 0, self::TREND_DAYS)];
    }

    /** Requests and appeals waiting for the instructor (oldest first), and their overdue returns. */
    private function inTasks(\Closure $scope, Carbon $now): array
    {
        $kinds = [
            'approve' => $scope()->where('status', 'pending_instructor')->orderBy('created_at', 'asc'),
            'appeal' => $scope()->where('status', 'pending_appeal')->orderBy('appealed_at', 'asc'),
            'overdue' => $scope()->overdue($now)->orderBy('return_date', 'asc'),
        ];
        $out = ['counts' => [], 'rows' => []];
        foreach ($kinds as $kind => $q) {
            $out['counts'][$kind] = (clone $q)->count();
            $out['rows'][$kind] = $q->with(['student', 'classCode'])->withSum('items as pieces', 'quantity')->limit(self::LIST_LIMIT)->get()
                ->map(fn (BorrowRequest $r) => [
                    'id' => (string) $r->id,
                    'kind' => $kind,
                    'status' => $r->status,
                    'studentId' => $r->student_id ? (string) $r->student_id : null,
                    'studentName' => $r->student ? trim($r->student->first_name . ' ' . $r->student->last_name) : null,
                    'studentPhotoUrl' => $r->student?->profile_photo_url,
                    'classLabel' => $r->classCode ? $this->classLabel($r->classCode) : null,
                    'pieces' => (int) ($r->pieces ?? 0),
                    'borrowDate' => $r->borrow_date?->toIso8601String(),
                    'returnDate' => $r->return_date?->toIso8601String(),
                    'createdAt' => $r->created_at?->toIso8601String(),
                    'appealReason' => $kind === 'appeal' ? $r->appeal_reason : null,
                    'daysOverdue' => $kind === 'overdue' && $r->return_date ? max(1, (int) ceil($r->return_date->diffInSeconds($now) / 86400)) : 0,
                ])->values()->all();
        }
        return $out;
    }

    /** The instructor's students who are overdue, owe a replacement or were late twice or more this semester. */
    private function inWatch(\Closure $scope, Carbon $now): array
    {
        $by = [];
        $touch = function ($u, $sid, $class) use (&$by) {
            $id = (string) $sid;
            $by[$id] ??= ['studentId' => $id, 'studentName' => $u ? trim($u->first_name . ' ' . $u->last_name) : 'Student',
                'studentPhotoUrl' => $u?->profile_photo_url, 'classLabel' => $class, 'overdueDays' => 0, 'overduePieces' => 0,
                'owes' => 0, 'owesItem' => null, 'lateTimes' => 0];
            return $id;
        };
        $scope()->overdue($now)->with(['student', 'classCode'])->withSum('items as pieces', 'quantity')->get()
            ->each(function (BorrowRequest $r) use (&$by, $touch, $now) {
                if (!$r->student_id) return;
                $id = $touch($r->student, $r->student_id, $r->classCode ? $this->classLabel($r->classCode) : null);
                $by[$id]['overdueDays'] = max($by[$id]['overdueDays'], max(1, (int) ceil($r->return_date->diffInSeconds($now) / 86400)));
                $by[$id]['overduePieces'] += (int) ($r->pieces ?? 0);
            });
        $reqIds = $scope()->pluck('id');
        ReplacementObligation::query()->where('status', 'pending')->whereIn('borrow_request_id', $reqIds)->with(['student'])->get()
            ->each(function ($o) use (&$by, $touch) {
                if (!$o->student_id) return;
                $id = $touch($o->student, $o->student_id, null);
                $by[$id]['owes'] += max(1, (int) ($o->amount - $o->amount_paid ?: $o->quantity));
                $by[$id]['owesItem'] ??= $o->item_name;
            });
        $scope()->whereNotNull('returned_at')->whereNotNull('return_date')
            ->where('returned_at', '>=', $this->semester($now)['startDate'])
            ->with(['student', 'classCode'])->get(['id', 'student_id', 'class_code_id', 'returned_at', 'return_date'])
            ->filter(fn ($r) => $r->returned_at->gt($r->return_date))
            ->groupBy('student_id')
            ->each(function (Collection $rows, $sid) use (&$by, $touch) {
                if (!$sid || $rows->count() < 2) return;
                $first = $rows->first();
                $id = $touch($first->student, $sid, $first->classCode ? $this->classLabel($first->classCode) : null);
                $by[$id]['lateTimes'] = $rows->count();
            });
        // Fill in a class for students found only through a replacement.
        foreach ($by as $id => $s) {
            if ($s['classLabel'] === null) {
                $r = $scope()->where('student_id', $id)->with('classCode')->latest('created_at')->first();
                $by[$id]['classLabel'] = $r?->classCode ? $this->classLabel($r->classCode) : null;
            }
        }
        $rows = collect($by)->values()->sortByDesc(fn ($s) => [$s['overdueDays'] > 0 ? 1 : 0, $s['overdueDays'], $s['owes'], $s['lateTimes']])->values();
        return [
            'counts' => ['all' => $rows->count(), 'overdue' => $rows->where('overdueDays', '>', 0)->count(), 'replace' => $rows->where('owes', '>', 0)->count(), 'late' => $rows->where('lateTimes', '>', 0)->count()],
            'rows' => $rows->take(20)->all(),
        ];
    }

    /** Equipment the instructor's classes borrowed this semester, top 5, with the change since last month. */
    private function inMostBorrowed(\Closure $scope, Carbon $now): array
    {
        $sem = $this->semester($now);
        $from = Carbon::parse($sem['startDate'])->min($now->copy()->startOfMonth()->subMonth());
        $reqs = $scope()->whereNotNull('picked_up_at')->where('picked_up_at', '>=', $from)->pluck('picked_up_at', 'id');
        $lines = BorrowRequestItem::query()->whereIn('borrow_request_id', $reqs->keys())->get(['borrow_request_id', 'item_id', 'name', 'category', 'quantity'])
            ->map(function ($l) use ($reqs, $now) {
                $at = $reqs[$l->borrow_request_id]->copy()->setTimezone($now->getTimezone());
                return ['key' => $l->item_id ? 'i' . $l->item_id : 'n' . mb_strtolower((string) $l->name), 'id' => $l->item_id ? (string) $l->item_id : null,
                    'name' => $l->name, 'category' => $l->category, 'qty' => (int) $l->quantity, 'at' => $at, 'ym' => $at->format('Y-m')];
            });
        $semStart = Carbon::parse($sem['startDate']);
        $thisYm = $now->format('Y-m');
        $lastYm = $now->copy()->startOfMonth()->subMonth()->format('Y-m');
        $rows = $lines->filter(fn ($l) => $l['at']->gte($semStart))->groupBy('key')->map(function (Collection $g, $key) use ($lines, $thisYm, $lastYm) {
            $mine = $lines->where('key', $key);
            return ['id' => $g->first()['id'], 'name' => $g->first()['name'], 'category' => $g->first()['category'], 'pieces' => $g->sum('qty'),
                'change' => $mine->where('ym', $thisYm)->sum('qty') - $mine->where('ym', $lastYm)->sum('qty')];
        })->sortByDesc('pieces')->values()->take(5);
        $pictures = InventoryItem::whereIn('id', $rows->pluck('id')->filter()->map(fn ($id) => (int) $id)->all())->pluck('picture', 'id');
        return $rows->map(fn ($r) => $r + ['picture' => $r['id'] ? ($pictures[(int) $r['id']] ?? null) : null])->all();
    }

    private function inClasses(Collection $classes, \Closure $scope): array
    {
        $out = $scope()->whereIn('status', BorrowRequest::OUT_STATUSES)->whereIn('class_code_id', $classes->pluck('id'))
            ->withSum('items as pieces', 'quantity')->get(['id', 'class_code_id']);
        return $classes->map(fn ($c) => $this->classRow($c) + [
            'out' => $out->where('class_code_id', $c->id)->count(),
            'piecesOut' => (int) $out->where('class_code_id', $c->id)->sum('pieces'),
        ])->values()->all();
    }

    /** Equipment the instructor's students have right now, out of how many the lab owns. */
    private function inEquipmentOut(\Closure $scope, Carbon $now): array
    {
        $reqs = $scope()->whereIn('status', BorrowRequest::OUT_STATUSES)->get(['id', 'student_id', 'return_date']);
        $lines = BorrowRequestItem::query()->whereIn('borrow_request_id', $reqs->pluck('id'))->get(['borrow_request_id', 'item_id', 'name', 'category', 'quantity']);
        $byReq = $reqs->keyBy('id');
        $ids = $lines->pluck('item_id')->filter()->unique()->map(fn ($id) => (int) $id)->all();
        $items = InventoryItem::whereIn('id', $ids)->get(['id', 'category', 'picture', 'quantity', 'donations'])->keyBy('id');
        $allOut = AvailabilityService::currentlyOut($ids);
        $rows = $lines->groupBy(fn ($l) => $l->item_id ? 'i' . $l->item_id : 'n' . $l->name)->map(function (Collection $g) use ($items, $allOut, $byReq, $now) {
            $first = $g->first();
            $item = $first->item_id ? $items->get((int) $first->item_id) : null;
            $shelf = $item ? max(0, (int) $item->quantity) + max(0, (int) $item->donations) : 0;
            $mine = (int) $g->sum('quantity');
            $late = $g->filter(fn ($l) => ($r = $byReq->get($l->borrow_request_id)) && $r->return_date && $r->return_date->lt($now))->sum('quantity');
            return ['id' => $first->item_id ? (string) $first->item_id : null, 'name' => $first->name, 'category' => $item?->category ?? $first->category,
                'picture' => $item?->picture, 'out' => $mine, 'owned' => max($mine, $shelf + ($first->item_id ? ($allOut[(int) $first->item_id] ?? $mine) : $mine)),
                'overdue' => (int) $late];
        })->sortByDesc(fn ($r) => [$r['overdue'] > 0 ? 1 : 0, $r['out']])->values();
        return ['pieces' => (int) $lines->sum('quantity'), 'students' => $reqs->pluck('student_id')->unique()->count(), 'rows' => $rows->take(20)->all()];
    }

    // ── Student ───────────────────────────────────────────────────────────

    /** GET /api/dashboard/student */
    public function student()
    {
        try {
            $now = Carbon::now();
            $user = auth()->user();
            $requests = BorrowRequest::with('items')->where('student_id', $user->id)->get();
            $obligations = ReplacementObligation::where('student_id', $user->id)->get();
            $sem = $this->semester($now);

            // Trust score week by week this semester (Monday to Sunday; the last point is now).
            $weekly = [];
            $w = Carbon::parse($sem['startDate'])->startOfWeek();
            while ($w->lte($now)) {
                $end = $w->copy()->endOfWeek();
                if ($end->gt($now)) $end = $now->copy();
                $weekly[] = ['week' => $w->format('Y-m-d'), 'score' => $this->trustAt($requests, $obligations, $end)];
                $w->addWeek();
            }
            $daily = [];
            foreach ($this->dayEnds($now) as $end) $daily[] = $this->trustAt($requests, $obligations, $end->min($now));

            $pending = $obligations->where('status', 'pending')->sortBy('due_date')->values();
            $owed = [];
            foreach ($this->dayEnds($now) as $end) {
                $owed[] = $obligations->filter(fn ($o) => $o->created_at && $o->created_at->lte($end)
                    && ($o->status === 'pending' || ($o->resolution_date && $o->resolution_date->gt($end))))->count();
            }
            [$earliest, $latest] = BorrowRequestController::bookingWindow();

            return response()->json([
                'trust' => ['weekly' => $weekly, 'daily' => $daily],
                'replacements' => [
                    'pending' => $pending->map(fn ($o) => [
                        'id' => (string) $o->id,
                        'requestId' => (string) $o->borrow_request_id,
                        'itemName' => $o->item_name,
                        'quantity' => max(1, (int) $o->amount - (int) $o->amount_paid),
                        'type' => $o->type,
                        'dueDate' => $o->due_date?->toIso8601String(),
                    ])->all(),
                    'history' => $owed,
                ],
                'booking' => ['earliest' => $earliest->format('Y-m-d'), 'latest' => $latest->format('Y-m-d')],
                'semester' => $sem,
                'generatedAt' => $now->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to build student dashboard: ' . $e->getMessage());
            return response()->json(['error' => 'Failed to load the dashboard'], 500);
        }
    }

    /** The trust score as it stood at $end, from what had happened by then. */
    private function trustAt(Collection $requests, Collection $obligations, Carbon $end): int
    {
        $done = fn ($t) => $t !== null && $t->lte($end);
        $reqs = $requests->filter(fn ($r) => $done($r->returned_at) || $done($r->missing_at) || $done($r->resolved_at)
            || ($r->status === 'cancelled' && $r->approved_at && $done($r->cancelled_at)))
            ->map(function ($r) use ($done) {
                $c = clone $r;
                if ($c->status === 'resolved' && !$done($c->resolved_at) && $done($c->missing_at)) $c->status = 'missing';
                return $c;
            });
        $obls = $obligations->filter(fn ($o) => $done($o->created_at))
            ->map(function ($o) use ($done) {
                $c = clone $o;
                if ($c->status === 'replaced' && !$done($c->resolution_date)) $c->status = 'pending';
                return $c;
            });
        return (int) StudentStatisticsService::computeTrustScore($reqs->values(), $obls->values())['score'];
    }

    // ── Shared ────────────────────────────────────────────────────────────

    /** Runs one card's read; a failure leaves that card empty instead of failing the page. */
    private function part(callable $fn)
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            report($e);
            return null;
        }
    }

    /** @return Carbon[] the end of each of the last 14 days, oldest first */
    private function dayEnds(Carbon $now): array
    {
        $start = $now->copy()->startOfDay()->subDays(self::KPI_DAYS - 1);
        return array_map(fn ($i) => $start->copy()->addDays($i)->endOfDay(), range(0, self::KPI_DAYS - 1));
    }

    /** @return string[] the last $n weekdays (Y-m-d), oldest first, ending today */
    private function schoolDays(Carbon $now, int $n): array
    {
        $days = [];
        $d = $now->copy()->startOfDay();
        while (count($days) < $n) {
            if (!$d->isWeekend()) array_unshift($days, $d->format('Y-m-d'));
            $d->subDay();
        }
        return $days;
    }

    /** The current semester: first (August to December), second (January to May) or summer (June, July). */
    private ?array $semesterCache = null;

    private function semester(Carbon $now): array
    {
        if ($this->semesterCache) return $this->semesterCache;
        $y = $now->year;
        if ($now->month >= 8) $out = ['startDate' => "{$y}-08-01", 'label' => 'First semester ' . $y . '-' . ($y + 1)];
        elseif ($now->month <= 5) $out = ['startDate' => "{$y}-01-01", 'label' => 'Second semester ' . ($y - 1) . '-' . $y];
        else $out = ['startDate' => "{$y}-06-01", 'label' => 'Summer ' . $y];

        // The name the school uses: the term most of the open classes are set to.
        $term = ClassCode::query()->where('is_archived', false)->where('is_active', true)
            ->get(['semester', 'academic_year'])
            ->countBy(fn ($c) => $c->semester . '|' . $c->academic_year)
            ->sortDesc()->keys()->first();
        if ($term) {
            [$s, $ay] = explode('|', $term, 2);
            $out['label'] = ($s === 'Summer' ? 'Summer' : "{$s} semester") . ($ay ? " {$ay}" : '');
        }
        return $this->semesterCache = $out;
    }

    private function classLabel(ClassCode $c): string
    {
        $course = trim((string) $c->course_code);
        $section = trim((string) $c->section);
        if ($course === '') return (string) $c->code;
        return $section !== '' ? "{$course} - {$section}" : $course;
    }

    private function classRow(ClassCode $c): array
    {
        return [
            'id' => (string) $c->id,
            'code' => $c->code,
            'label' => $this->classLabel($c),
            'courseCode' => $c->course_code,
            'courseName' => $c->course_name,
            'section' => $c->section,
            'semester' => $c->semester,
            'academicYear' => $c->academic_year,
            'enrolled' => (int) ($c->students_count ?? 0),
            'max' => (int) $c->max_enrollment,
        ];
    }
}

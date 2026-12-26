<?php

namespace App\Services;

use App\Models\ReplacementObligation;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Writes the sample activity for SampleData: six months of closed requests,
 * walk-ins, replacement cases, donations and stock adjustments, plus requests
 * waiting at every stage, all dated from the moment it runs.
 *
 * The records follow the rules the app itself enforces:
 *  - a request is placed two or three days before its pickup day and is due
 *    back the same day;
 *  - a student has one request at a time, for a class they are enrolled in;
 *  - every pickup and return has a stock ledger row, and no item is ever lent
 *    beyond what is on the shelf, counting real bookings;
 *  - a lost or broken piece opens a replacement case at the usual ratio.
 *
 * Only students who have never signed in are used, so nobody is emailed. The
 * demo student additionally gets a few finished requests and nothing open.
 *
 * Times are worked out on the lab's clock and stored in UTC.
 */
class SampleDataBuilder
{
    private const TZ = 'Asia/Manila';

    /** The test account presenters sign in with (DatabaseSeeder). */
    public const DEMO_STUDENT_EMAIL = '202311564@gordoncollege.edu.ph';

    public const HISTORY_MONTHS = 6;

    /** Requests waiting at each stage. */
    public const WAITING = [
        'pending_instructor' => 8,
        'approved_instructor' => 6,
        'ready_for_pickup' => 5,
        'borrowed' => 4,
        'pending_return' => 2,
        'overdue' => 2,
        'overdue_notice' => 1,
        'missing' => 4,
    ];
    public const WALK_INS_OUT = 3;

    /** Pickups per weekday, lowest and highest, by month: quiet in the break, busy late in a term. */
    private const PICKUPS_PER_DAY = [
        1 => [2, 4], 2 => [3, 4], 3 => [3, 5], 4 => [2, 4], 5 => [3, 5], 6 => [1, 2],
        7 => [1, 3], 8 => [2, 4], 9 => [3, 4], 10 => [3, 5], 11 => [3, 5], 12 => [3, 4],
    ];

    /** Fixed-date public holidays (month-day): the lab lends nothing. */
    private const HOLIDAYS = ['01-01', '04-09', '05-01', '06-12', '08-21', '11-01', '11-02', '11-30', '12-08', '12-24', '12-25', '12-30', '12-31'];

    private const PURPOSES = ['Laboratory practical', 'Group recipe testing', 'Plating and presentation activity'];
    private const REJECT_REASONS = [
        'The equipment is needed for a scheduled laboratory class that day.',
        'Please send one request for the whole group through your leader.',
        'This is not part of the activity for the week.',
    ];
    private const DAMAGE_NOTES = ['Chipped during the laboratory session.', 'Handle came loose while in use.', 'Cracked after it was dropped.'];
    private const MISSING_NOTES = ['Not returned with the set.', 'Could not be found after cleanup.'];

    private Carbon $now;
    private Carbon $today;

    private User $custodian;
    private User $admin;
    private int $instructorId;

    /** @var array<int, array{id:int, code:string, semester:string, purposes:array, instructorId:int, students:array}> */
    private array $classes = [];
    /** @var array<int, User> */
    private array $people = [];
    /** @var array<int, object> */
    private array $items = [];
    /** @var array<int, float> */
    private array $itemWeights = [];
    private float $weightTotal = 0;
    /** @var array<int, int> units that may be lent at once */
    private array $capacity = [];
    /** @var array<int, array<string, int>> units lent per day */
    private array $lent = [];
    /** @var array<int, array<int, array{0:Carbon, 1:?Carbon}>> when each student has a request or walk-in open */
    private array $periods = [];

    private array $requests = [];
    private array $walkIns = [];
    private array $deeds = [];
    private array $adjustments = [];

    /** @var array<string, int[]> record type => ids written */
    private array $written = [];

    /**
     * Writes everything. Call inside a transaction.
     *
     * @return array<string, int[]> ids written, by table
     * @throws \DomainException when the system has nothing to build samples from
     */
    public function build(): array
    {
        $this->now = Carbon::now(self::TZ);
        $this->today = $this->now->copy()->startOfDay();

        // Repeatable within a day, then random again for the rest of the app.
        mt_srand((int) $this->today->format('Ymd'));
        try {
            $this->loadPeople();
            $this->loadItems();

            // What is waiting now comes first, so it gets its pick of the stock.
            $this->planWaiting();
            $this->planDemoStudent();
            $this->planHistory();
            $this->planWalkIns();
            $this->planDonations();
            $this->planAdjustments();

            $this->write();
        } finally {
            mt_srand();
        }

        return $this->written;
    }

    // ── What the samples are built from ─────────────────────────────────────

    private function loadPeople(): void
    {
        $staff = fn (array $roles) => User::whereIn('role', $roles)->where('is_active', true)->orderBy('id')->first();
        $custodian = $staff(['custodian']);
        $admin = $staff(['admin']) ?? $staff(['superadmin']);
        if (!$custodian || !$admin) {
            throw new \DomainException('Add an active custodian and an admin account first.');
        }
        $this->custodian = $custodian;
        $this->admin = $admin;

        $demoId = User::where('email', self::DEMO_STUDENT_EMAIL)->value('id');

        // Anyone with real activity is left alone.
        $busy = DB::table('borrow_requests')->distinct()->pluck('student_id')
            ->concat(DB::table('walk_in_transactions')->whereNotNull('student_id')->distinct()->pluck('student_id'))
            ->concat(DB::table('replacement_obligations')->whereNotNull('student_id')->distinct()->pluck('student_id'))
            ->flip();

        $students = User::where('role', 'student')->where('is_active', true)
            ->whereNull('last_login')
            ->where(fn ($q) => $q->whereNull('enrollment_status')->orWhere('enrollment_status', 'Officially Enrolled'))
            ->orderBy('id')->get()
            ->reject(fn ($s) => $busy->has($s->id) || $s->id === $demoId)
            ->keyBy('id');

        $instructors = User::where('role', 'instructor')->where('is_active', true)->orderBy('id')->get()->keyBy('id');
        $teaches = DB::table('class_code_instructor')->orderBy('class_code_id')->orderBy('user_id')->get()->groupBy('class_code_id');
        $enrolled = DB::table('class_code_student')->orderBy('user_id')->get(['class_code_id', 'user_id'])->groupBy('class_code_id');
        $purposes = $this->coursePurposes();

        // Presenters use the base instructor account when it teaches a class.
        $base = $instructors->first(fn ($u) => User::isBaseStaffEmail($u->email));

        foreach (DB::table('class_codes')->where('is_active', true)->where('is_archived', false)->orderBy('id')->get() as $class) {
            $ids = ($enrolled[$class->id] ?? collect())->pluck('user_id')->map(fn ($id) => (int) $id);
            $taughtBy = ($teaches[$class->id] ?? collect())->pluck('user_id')->map(fn ($id) => (int) $id)->filter(fn ($id) => $instructors->has($id))->values();
            if ($taughtBy->isEmpty()) {
                continue;
            }
            $this->classes[] = [
                'id' => (int) $class->id,
                'code' => $class->code,
                'semester' => $class->semester,
                'purposes' => $purposes[$class->course_code] ?? self::PURPOSES,
                'instructorId' => $base && $taughtBy->contains($base->id) ? $base->id : $taughtBy[0],
                'students' => $ids->filter(fn ($id) => $students->has($id))->values()->all(),
                'hasDemoStudent' => $demoId && $ids->contains((int) $demoId),
            ];
        }

        $used = collect($this->classes)->pluck('students')->flatten()->unique();
        if ($used->count() < 60) {
            throw new \DomainException('Sample data needs at least 60 enrolled students who have never signed in, in classes with an instructor.');
        }

        $this->instructorId = $base?->id ?? collect($this->classes)->countBy('instructorId')->sortDesc()->keys()->first();
        if (!collect($this->classes)->contains(fn ($c) => $c['instructorId'] === $this->instructorId && $c['students'])) {
            $this->instructorId = collect($this->classes)->countBy('instructorId')->sortDesc()->keys()->first();
        }

        $this->people = $students->only($used->all())->keyBy('id')->all() + $instructors->all()
            + [$custodian->id => $custodian, $admin->id => $admin];
        if ($demoId) {
            $this->people[$demoId] = User::find($demoId);
        }
    }

    /** The activities each laboratory course lists in the prospectus file. */
    private function coursePurposes(): array
    {
        $data = json_decode((string) @file_get_contents(database_path('seed-data/courses.json')), true);
        return collect($data['courses'] ?? [])->filter(fn ($c) => !empty($c['purposes']))->pluck('purposes', 'code')->all();
    }

    private function loadItems(): void
    {
        $models = \App\Models\InventoryItem::where('archived', false)->orderBy('id')->lockForUpdate()->get();

        // Real bookings for today and the days samples are booked on keep their units.
        $dates = [];
        for ($i = 0; $i <= 3; $i++) {
            $dates[] = $this->today->copy()->addDays($i)->toDateString();
        }
        $availability = AvailabilityService::forDates($models, $dates);

        foreach ($models as $item) {
            $free = max(0, (int) $item->quantity) + max(0, (int) $item->donations);
            foreach ($availability[$item->id] ?? [] as $day) {
                $free = min($free, (int) $day['free']);
            }
            // At most half is lent at once: the audience borrows too, and even
            // if every lent unit were lost the shelf could not run below zero.
            $capacity = intdiv($free, 2);
            if ($capacity > 0) {
                $this->items[$item->id] = $item;
                $this->capacity[$item->id] = $capacity;
            }
        }
        if (count($this->items) < 20) {
            throw new \DomainException('Sample data needs at least 20 items in the catalog with two or more units on the shelf.');
        }

        // Some equipment is asked for far more often than the rest.
        $ids = array_keys($this->items);
        shuffle($ids);
        foreach ($ids as $rank => $id) {
            $this->itemWeights[$id] = 1 / (($rank + 3) ** 0.8);
        }
        $this->weightTotal = array_sum($this->itemWeights);
    }

    // ── Planning ────────────────────────────────────────────────────────────

    /** Requests at every stage, so each role has work to do right away. */
    private function planWaiting(): void
    {
        $day = fn (int $offset) => $this->today->copy()->addDays($offset);
        $mine = $this->presenterClasses();

        // Longest-running first, so nobody is reused while still busy.
        for ($i = 0; $i < self::WAITING['missing']; $i++) {
            $pickup = $this->weekdayOf([[6, 5, 7], [4, 5, 3], [3, 2, 4], [1, 2, 3]][$i % 4]);
            $this->planFinished($mine, $pickup, 'missing', partial: $i === 0);
        }

        $notice = $this->weekdayOf([5, 4, 6]);
        for ($i = 0; $i < self::WAITING['overdue_notice']; $i++) {
            $due = $notice->copy()->setTime(17, 0);
            $this->planOut($mine, $notice, $due, 'borrowed', $due->copy()->addDays(OverdueEnforcement::GRACE_DAYS)->addMinutes(mt_rand(1, 59)));
        }
        for ($i = 0; $i < self::WAITING['overdue']; $i++) {
            $pickup = $this->weekdayOf($i % 2 ? [2, 1] : [1, 2]);
            $this->planOut($mine, $pickup, $pickup->copy()->setTime(16 + $i % 2, 0), 'borrowed');
        }

        $back = $this->laterToday(17);
        for ($i = 0; $i < self::WAITING['borrowed']; $i++) {
            $this->planOut($mine, $day(0), $back, 'borrowed');
        }
        for ($i = 0; $i < self::WAITING['pending_return']; $i++) {
            $this->planOut($mine, $day(0), $back, 'pending_return');
        }

        for ($i = 0; $i < self::WAITING['ready_for_pickup']; $i++) {
            $hour = min(16, max(9 + $i, $this->now->hour + 1));
            $pickup = $day(0)->setTime($hour, 0);
            [$submitted, $approved, $ready] = $this->stepsBefore($pickup);
            $this->addRequest($mine, $submitted, $pickup, $pickup->copy()->setTime(17, 0), 'ready_for_pickup', [
                'approved_at' => $approved, 'released_at' => $ready,
            ]);
        }

        for ($i = 0; $i < self::WAITING['approved_instructor']; $i++) {
            $submitted = $day(-1)->setTime(8 + $i, mt_rand(0, 59));
            $pickup = $this->bookedDay($submitted, $i)->setTime(8 + $i, 0);
            $this->addRequest($mine, $submitted, $pickup, $pickup->copy()->setTime(17, 0), 'approved_instructor', [
                'approved_at' => $submitted->copy()->addMinutes(mt_rand(90, 300)),
            ]);
        }

        // Placed through the day so far, the latest a few minutes ago.
        $from = $this->now->copy()->subHours(9)->max($this->today);
        $span = max(60, (int) $from->diffInSeconds($this->now, true));
        $count = self::WAITING['pending_instructor'];
        for ($i = 0; $i < $count; $i++) {
            $submitted = $from->copy()->addSeconds((int) ($span * ($i + 1) / ($count + 1)));
            $pickup = $this->bookedDay($submitted, $i)->setTime(8 + $i, 0);
            $this->addRequest($mine, $submitted, $pickup, $pickup->copy()->setTime(17, 0), 'pending_instructor');
        }
    }

    /** Finished requests for the account presenters sign in with; nothing left open. */
    private function planDemoStudent(): void
    {
        $student = collect($this->people)->first(fn ($u) => $u->email === self::DEMO_STUDENT_EMAIL);
        $classes = array_values(array_filter($this->classes, fn ($c) => $c['hasDemoStudent']));
        if (!$student || !$classes) {
            return;
        }

        foreach ([118, 90, 62, 34, 13] as $daysAgo) {
            $pickup = $this->today->copy()->subDays($daysAgo);
            while (!$this->isLabDay($pickup)) {
                $pickup->subDay();
            }
            // Nothing that would overlap the account's own requests.
            $overlaps = DB::table('borrow_requests')->where('student_id', $student->id)
                ->whereBetween('created_at', [$pickup->copy()->subDays(8)->utc(), $pickup->copy()->addDays(8)->utc()])
                ->exists();
            if (!$overlaps) {
                $this->planFinished($this->inSeason($classes, $pickup), $pickup, 'returned', studentId: (int) $student->id);
            }
        }
    }

    /** Closed requests for every lab day of the past months, up to yesterday. */
    private function planHistory(): void
    {
        $day = $this->today->copy()->subMonthsNoOverflow(self::HISTORY_MONTHS)->addDays(3);
        for (; $day->lt($this->today); $day->addDay()) {
            if (!$this->isLabDay($day)) {
                continue;
            }
            [$low, $high] = self::PICKUPS_PER_DAY[$day->month];
            $pickups = mt_rand($low, $high) + ($day->isTuesday() || $day->isWednesday() ? 1 : 0);
            $classes = $this->inSeason($this->classes, $day);

            for ($i = 0; $i < $pickups; $i++) {
                $roll = mt_rand(1, 100);
                $outcome = match (true) {
                    $roll <= 6 => 'rejected',
                    $roll <= 11 => 'cancelled',
                    $roll <= 14 => 'expired',
                    $roll <= 20 => 'resolved',
                    default => 'returned',
                };
                $this->planFinished($classes, $day->copy(), $outcome);
            }
        }
    }

    /** One request that has run its course (or, for 'missing', is waiting for the replacement). */
    private function planFinished(array $classes, Carbon $day, string $outcome, bool $partial = false, ?int $studentId = null): void
    {
        $pickup = $day->copy()->setTime(mt_rand(8, 13), 0);
        $due = $pickup->copy()->addHours(mt_rand(3, 6))->min($day->copy()->setTime(17, 0));
        [$submitted, $approved, $ready] = $this->stepsBefore($pickup);

        if ($outcome === 'rejected') {
            $this->addRequest($classes, $submitted, $pickup, $due, $outcome, [
                'rejected_at' => $approved, 'reject_reason' => self::REJECT_REASONS[mt_rand(0, 2)],
            ], closedAt: $approved, studentId: $studentId);
            return;
        }
        if ($outcome === 'cancelled') {
            $at = $submitted->copy()->addMinutes(mt_rand(10, max(11, (int) $submitted->diffInMinutes($approved, true) - 1)));
            $this->addRequest($classes, $submitted, $pickup, $due, $outcome, ['cancelled_at' => $at], closedAt: $at, studentId: $studentId);
            return;
        }
        if ($outcome === 'expired') {
            // The hourly sweep closes it once the pickup day has passed on the server's (UTC) clock.
            $at = $day->copy()->addDay()->setTime(8, 0);
            if ($at->lt($this->now)) {
                $this->addRequest($classes, $submitted, $pickup, $due, $outcome, [
                    'approved_at' => $approved, 'released_at' => $ready, 'expired_at' => $at,
                ], closedAt: $at, studentId: $studentId);
                return;
            }
            $outcome = 'returned';
        }

        $pickedUp = $pickup->copy()->addMinutes(mt_rand(0, 25))->max($ready);
        $returned = $due->copy()->subMinutes(mt_rand(5, 75));
        if ($outcome === 'returned' && $studentId === null && mt_rand(1, 100) <= 12) {
            // Late: the next lab day, or later the same week.
            $late = $this->nextWeekday($day->copy()->addDays(mt_rand(1, 2)))->setTime(mt_rand(8, 11), mt_rand(0, 59));
            if ($late->lt($this->now) && $late->diffInHours($due, true) < 24 * OverdueEnforcement::GRACE_DAYS) {
                $returned = $late;
            }
        }

        $case = null;
        $closedAt = $returned;
        if ($outcome === 'resolved' || $outcome === 'missing') {
            $received = null;
            $pieces = 0;
            if ($outcome === 'resolved') {
                $received = $this->nextWeekday($day->copy()->addDays(mt_rand(2, 9)))->setTime(mt_rand(8, 16), mt_rand(0, 59));
                $pieces = ReplacementObligation::DEFAULT_RATIO;
                if ($received->gte($this->now)) {
                    $outcome = 'returned';
                    $received = null;
                }
            } elseif ($partial) {
                $received = $returned->copy()->addDay()->setTime(10, mt_rand(0, 59))->min($this->now->copy()->subMinutes(5));
                $pieces = 1;
            }
            if ($outcome !== 'returned') {
                $missing = mt_rand(1, 100) <= 35;
                $notes = $missing ? self::MISSING_NOTES : self::DAMAGE_NOTES;
                $case = [
                    'type' => $missing ? 'missing' : 'damaged',
                    'remark' => $notes[mt_rand(0, count($notes) - 1)],
                    'receivedAt' => $received,
                    'pieces' => $pieces,
                ];
                $closedAt = $outcome === 'resolved' ? $received : null;
            }
        }

        $this->addRequest($classes, $submitted, $pickup, $due, $outcome, [
            'approved_at' => $approved, 'released_at' => $ready, 'picked_up_at' => $pickedUp, 'returned_at' => $returned,
            'resolved_at' => $outcome === 'resolved' ? $closedAt : null,
        ], closedAt: $closedAt, case: $case, studentId: $studentId);
    }

    /** A request whose equipment is with the student now. */
    private function planOut(array $classes, Carbon $day, Carbon $due, string $status, ?Carbon $noticeAt = null): void
    {
        $pickup = $day->copy()->setTime(8, 0);
        [$submitted, $approved, $ready] = $this->stepsBefore($pickup);
        $pickedUp = $pickup->copy()->addMinutes(mt_rand(5, 40));
        $handedBack = null;
        if ($day->isSameDay($this->today)) {
            $pickedUp = $this->alreadyToday($pickedUp, mt_rand(15, 40));
            $handedBack = $status === 'pending_return' ? $this->now->copy()->subMinutes(mt_rand(3, 12))->max($pickedUp) : null;
        }
        $ready = $ready->min($pickedUp);

        $this->addRequest($classes, $submitted, $pickup, $due, $status, [
            'approved_at' => $approved, 'released_at' => $ready, 'picked_up_at' => $pickedUp,
            'returned_at' => $handedBack, 'overdue_notice_sent_at' => $noticeAt,
        ]);
    }

    /**
     * Picks a student and equipment for a request and keeps it, or drops it
     * when nobody is free or the shelf has nothing left for those days.
     *
     * @param  array<string, mixed>  $fields
     */
    private function addRequest(
        array $classes,
        Carbon $submitted,
        Carbon $pickup,
        Carbon $due,
        string $status,
        array $fields = [],
        ?Carbon $closedAt = null,
        ?array $case = null,
        ?int $studentId = null,
    ): bool {
        $class = null;
        for ($try = 0; $try < 25 && !$class; $try++) {
            $candidate = $classes[mt_rand(0, count($classes) - 1)];
            if ($studentId !== null) {
                $class = $candidate;
                break;
            }
            if (!$candidate['students']) {
                continue;
            }
            $id = $candidate['students'][mt_rand(0, count($candidate['students']) - 1)];
            if ($this->isFree($id, $submitted, $closedAt)) {
                $class = $candidate;
                $studentId = $id;
            }
        }
        if (!$class) {
            return false;
        }

        // Units are off the shelf from pickup until they are back.
        $lastDay = in_array($status, ['borrowed', 'pending_return'], true)
            ? $this->today->copy()->addDays(3)
            : ($fields['returned_at'] ?? $pickup);
        $lines = $this->takeEquipment($pickup, $lastDay, mt_rand(2, 4), 3);
        if (!$lines) {
            return false;
        }
        if ($case) {
            // The lost piece leaves the shelf for good.
            $this->capacity[array_key_first($lines)]--;
        }

        $this->occupy($studentId, $submitted, $closedAt);
        $this->requests[] = compact('class', 'studentId', 'submitted', 'pickup', 'due', 'status', 'fields', 'lines', 'case') + [
            'purpose' => $class['purposes'][mt_rand(0, count($class['purposes']) - 1)],
        ];
        return true;
    }

    /** One request at a time: the period must not touch any other the student has. */
    private function isFree(int $studentId, Carbon $from, ?Carbon $to): bool
    {
        foreach ($this->periods[$studentId] ?? [] as [$start, $end]) {
            if (($to === null || $start->lte($to)) && ($end === null || $end->gte($from))) {
                return false;
            }
        }
        return true;
    }

    private function occupy(int $studentId, Carbon $from, ?Carbon $to): void
    {
        $this->periods[$studentId][] = [$from, $to];
    }

    /** @return array<int, int> item id => units, kept off the shelf for those days */
    private function takeEquipment(Carbon $from, Carbon $until, int $kinds, int $most): array
    {
        $days = [];
        for ($d = $from->copy()->startOfDay(); $d->lte($until); $d->addDay()) {
            $days[] = $d->toDateString();
        }

        $lines = [];
        for ($try = 0; $try < 40 && count($lines) < $kinds; $try++) {
            $id = $this->weightedItem();
            if (isset($lines[$id])) {
                continue;
            }
            $busiest = 0;
            foreach ($days as $day) {
                $busiest = max($busiest, $this->lent[$id][$day] ?? 0);
            }
            $limit = min($most, (int) ($this->items[$id]->max_quantity_per_request ?: $most), $this->capacity[$id] - $busiest);
            if ($limit < 1) {
                continue;
            }
            $units = mt_rand(1, $limit);
            foreach ($days as $day) {
                $this->lent[$id][$day] = ($this->lent[$id][$day] ?? 0) + $units;
            }
            $lines[$id] = $units;
        }
        return $lines;
    }

    private function weightedItem(): int
    {
        $point = mt_rand() / mt_getrandmax() * $this->weightTotal;
        foreach ($this->itemWeights as $id => $weight) {
            if (($point -= $weight) <= 0) {
                return $id;
            }
        }
        return array_key_last($this->itemWeights);
    }

    private function planWalkIns(): void
    {
        $purposes = ['Makeup laboratory session', 'Extra practice before the practical exam', 'Plating rehearsal', 'Group activity preparation'];
        $add = function (array $classes, Carbon $out, Carbon $due, ?Carbon $returned) use ($purposes) {
            for ($try = 0; $try < 25; $try++) {
                $class = $classes[mt_rand(0, count($classes) - 1)];
                if (!$class['students']) {
                    continue;
                }
                $id = $class['students'][mt_rand(0, count($class['students']) - 1)];
                if (!$this->isFree($id, $out, $returned)) {
                    continue;
                }
                $lines = $this->takeEquipment($out, $returned ?? $this->today->copy()->addDays(3), mt_rand(1, 3), 2);
                if ($lines) {
                    $this->occupy($id, $out, $returned);
                    $this->walkIns[] = compact('class', 'out', 'due', 'returned', 'lines') + [
                        'studentId' => $id, 'purpose' => $purposes[mt_rand(0, 3)],
                    ];
                }
                return;
            }
        };

        $mine = $this->presenterClasses();
        for ($i = 0; $i < self::WALK_INS_OUT; $i++) {
            $out = $this->alreadyToday($this->today->copy()->setTime(8 + $i, mt_rand(0, 59)), 10 + 12 * $i);
            $add($mine, $out, $i === 2 ? $this->today->copy()->addDay()->setTime(17, 0) : $this->laterToday(17), null);
        }

        $day = $this->today->copy()->subMonthsNoOverflow(self::HISTORY_MONTHS)->addDays(3);
        for (; $day->lt($this->today); $day->addDay()) {
            if (!$this->isLabDay($day) || mt_rand(1, 100) > 40) {
                continue;
            }
            $out = $day->copy()->setTime(mt_rand(8, 13), mt_rand(0, 59));
            $due = $day->copy()->setTime(17, 0);
            $returned = $due->copy()->subMinutes(mt_rand(10, 150));
            if (mt_rand(1, 100) <= 10) {
                $late = $this->nextWeekday($day->copy()->addDay())->setTime(9, mt_rand(0, 59));
                $returned = $late->lt($this->now) ? $late : $returned;
            }
            $add($this->inSeason($this->classes, $day), $out, $due, $returned);
        }
    }

    /** Class donations through the period, each a deed with one to three items. */
    private function planDonations(): void
    {
        foreach ([172, 141, 117, 88, 64, 40, 19, 6] as $daysAgo) {
            $at = $this->today->copy()->subDays($daysAgo);
            while (!$this->isLabDay($at)) {
                $at->subDay();
            }
            $at->setTime(mt_rand(9, 15), mt_rand(0, 59));
            $class = $this->classes[mt_rand(0, count($this->classes) - 1)];
            while (!$class['students']) {
                $class = $this->classes[mt_rand(0, count($this->classes) - 1)];
            }
            $lines = [];
            for ($i = mt_rand(1, 3); $i > 0; $i--) {
                $id = $this->weightedItem();
                $lines[$id] = [mt_rand(2, 6), (float) ($this->items[$id]->unit_price ?: mt_rand(6, 45) * 10)];
            }
            $this->deeds[] = ['at' => $at, 'class' => $class, 'studentId' => $class['students'][0], 'lines' => $lines];
        }
    }

    /** The custodian's own corrections: purchases, recounts and breakage. */
    private function planAdjustments(): void
    {
        $plan = [
            [165, 6, 'New purchase: additional units for the laboratory'], [150, -1, 'Broken during cleaning'],
            [131, 1, 'Found during recount'], [112, 4, 'New purchase: replacement set'], [101, -1, 'Worn out, disposed'],
            [83, -1, 'Cracked, no longer safe to use'], [70, 3, 'New purchase: additional units for the laboratory'],
            [52, 1, 'Found during recount'], [37, -1, 'Broken during cleaning'], [26, 2, 'New purchase: replacement set'],
            [16, -1, 'Rusted, disposed'], [9, 1, 'Found during recount'], [5, 3, 'New purchase: additional units for the laboratory'],
            [2, -1, 'Chipped, removed from use'],
        ];
        foreach ($plan as [$daysAgo, $change, $reason]) {
            $at = $this->today->copy()->subDays($daysAgo);
            while (!$this->isLabDay($at)) {
                $at->subDay();
            }
            $at->setTime(mt_rand(8, 16), mt_rand(0, 59));

            for ($try = 0; $try < 60; $try++) {
                $id = $this->weightedItem();
                $busiest = max([0, ...array_values($this->lent[$id] ?? [])]);
                if ($change < 0 && $this->capacity[$id] + $change < max(1, $busiest)) {
                    continue;
                }
                if ($change < 0) {
                    $this->capacity[$id] += $change;
                }
                $this->adjustments[] = compact('at', 'change', 'reason') + ['itemId' => $id];
                break;
            }
        }
    }

    // ── Dates ───────────────────────────────────────────────────────────────

    private function isLabDay(Carbon $day): bool
    {
        return !$day->isWeekend() && !in_array($day->format('m-d'), self::HOLIDAYS, true);
    }

    private function nextWeekday(Carbon $day): Carbon
    {
        while ($day->isWeekend()) {
            $day->addDay();
        }
        return $day;
    }

    /** The first of these days ago that is a weekday, or the first one. */
    private function weekdayOf(array $daysAgo): Carbon
    {
        foreach ($daysAgo as $n) {
            $day = $this->today->copy()->subDays($n);
            if (!$day->isWeekend()) {
                return $day;
            }
        }
        return $this->today->copy()->subDays($daysAgo[0]);
    }

    /** A bookable day for a request placed now: two or three days ahead, on a weekday if there is one. */
    private function bookedDay(Carbon $submitted, int $seed): Carbon
    {
        $days = [$submitted->copy()->startOfDay()->addDays(2), $submitted->copy()->startOfDay()->addDays(3)];
        $weekdays = array_values(array_filter($days, fn ($d) => !$d->isWeekend())) ?: $days;
        return $weekdays[$seed % count($weekdays)]->copy();
    }

    /**
     * When a request for this pickup was placed, approved and made ready:
     * placed two or three days ahead, answered in lab hours, prepared the
     * afternoon before (or that morning, after a weekend).
     *
     * @return array{0:Carbon, 1:Carbon, 2:Carbon}
     */
    private function stepsBefore(Carbon $pickup): array
    {
        $day = $pickup->copy()->startOfDay();
        $submitted = $day->copy()->subDays(mt_rand(2, 3))->setTime(mt_rand(7, 17), mt_rand(0, 59));
        $approved = $submitted->copy()->addMinutes(mt_rand(25, 300));
        if ($approved->hour >= 18) {
            $approved = $approved->copy()->addDay()->setTime(mt_rand(7, 9), mt_rand(0, 59));
        }
        $before = $day->copy()->subDay();
        $ready = $before->isWeekend()
            ? $day->copy()->setTime(7, mt_rand(5, 55))
            : $before->setTime(mt_rand(13, 16), mt_rand(0, 59));

        // For a pickup today the early-morning step may not have happened yet.
        if ($ready->gte($this->now)) {
            $ready = $approved->copy()->addMinutes(30);
        }
        return [$submitted, $approved, $ready];
    }

    /** A time today that has already passed. */
    private function alreadyToday(Carbon $at, int $minutesAgo): Carbon
    {
        return $at->copy()->min($this->now->copy()->subMinutes($minutesAgo))->max($this->today);
    }

    /** The given hour today, or the next full hour with time to spare if that has passed. */
    private function laterToday(int $hour): Carbon
    {
        return $this->today->copy()->setTime($hour, 0)
            ->max($this->now->copy()->startOfHour()->addHours(2))
            ->min($this->today->copy()->setTime(23, 59));
    }

    /** This semester's classes of the instructor account used for presenting. */
    private function presenterClasses(): array
    {
        return $this->inSeason(
            array_filter($this->classes, fn ($c) => $c['instructorId'] === $this->instructorId && $c['students']),
            $this->today,
        );
    }

    /** Classes of the semester running that month (all of them if none match). */
    private function inSeason(array $classes, Carbon $day): array
    {
        $semester = $day->month >= 7 ? 'First' : 'Second';
        return array_values(array_filter($classes, fn ($c) => stripos($c['semester'], $semester) === 0)) ?: array_values($classes);
    }

    // ── Writing ─────────────────────────────────────────────────────────────

    /** @var array<int, array<string, mixed>> stock moves in the order planned */
    private array $moves = [];

    private function write(): void
    {
        usort($this->requests, fn ($a, $b) => $a['submitted'] <=> $b['submitted']);
        usort($this->walkIns, fn ($a, $b) => $a['out'] <=> $b['out']);

        $this->writeRequests();
        $this->writeWalkIns();
        $this->writeDonations();
        foreach ($this->adjustments as $a) {
            $this->move($a['at'], $a['itemId'], $a['change'], 'adjustment', $a['reason'], 'manual', null, null, $this->custodian);
        }
        $this->writeLedger();
    }

    private function writeRequests(): void
    {
        $lines = [];
        $events = [];
        $cases = [];

        foreach ($this->requests as $r) {
            $f = $r['fields'];
            $student = $this->people[$r['studentId']];
            $instructor = $this->people[$r['class']['instructorId']];
            $handled = isset($f['released_at']);
            $last = collect([$r['submitted'], ...array_filter($f, fn ($v) => $v instanceof Carbon), $r['case']['receivedAt'] ?? null])->filter()->max();

            $id = DB::table('borrow_requests')->insertGetId([
                'student_id' => $student->id,
                'instructor_id' => $instructor->id,
                'custodian_id' => $handled ? $this->custodian->id : null,
                'class_code_id' => $r['class']['id'],
                'purpose' => $r['purpose'],
                'usage_location' => 'school',
                'borrow_date' => $this->utc($r['pickup']),
                'return_date' => $this->utc($r['due']),
                'status' => $r['status'],
                'reject_reason' => $f['reject_reason'] ?? null,
                'cancelled_by' => $r['status'] === 'cancelled' ? $student->id : null,
                'created_by' => $student->id,
                'updated_by' => match (true) {
                    in_array($r['status'], ['pending_instructor', 'cancelled', 'pending_return'], true) => $student->id,
                    in_array($r['status'], ['approved_instructor', 'rejected'], true) => $instructor->id,
                    default => $this->custodian->id,
                },
                'created_at' => $this->utc($r['submitted']),
                'updated_at' => $this->utc($last),
            ] + collect(['approved_at', 'rejected_at', 'released_at', 'picked_up_at', 'returned_at', 'resolved_at', 'expired_at', 'cancelled_at', 'overdue_notice_sent_at'])
                ->mapWithKeys(fn ($c) => [$c => $this->utc($f[$c] ?? null)])->all());
            $this->written['borrow_requests'][] = $id;

            $code = 'REQ-' . strtoupper(substr((string) $id, -6));
            $inspected = isset($f['returned_at']) && $r['status'] !== 'pending_return';
            $first = true;
            foreach ($r['lines'] as $itemId => $units) {
                $item = $this->items[$itemId];
                $bad = $first && $r['case'] ? 1 : 0;
                $first = false;
                $missing = $bad && $r['case']['type'] === 'missing' ? 1 : 0;
                $notes = $bad ? "Student: {$this->name($student)} | Leader/Instructor: {$this->name($instructor)} | Lab Session Date: {$r['pickup']->toDateString()} | Remarks: {$r['case']['remark']}" : null;
                $dueBack = $bad ? $this->utc($f['returned_at']->copy()->addDays(7)) : null;

                $lines[] = [
                    'borrow_request_id' => $id,
                    'item_id' => $itemId,
                    'name' => $item->name,
                    'quantity' => $units,
                    'category' => $item->category,
                    'picture' => $item->picture,
                    'inspection_status' => $inspected ? ($bad ? $r['case']['type'] : 'good') : null,
                    'inspection_date' => $inspected ? $this->utc($f['returned_at']) : null,
                    'inspected_by' => $inspected ? $this->custodian->id : null,
                    'inspection_notes' => $notes,
                    'inspection_remarks' => $bad ? $r['case']['remark'] : null,
                    'replacement_quantity' => $bad ?: null,
                    'due_date' => $dueBack,
                    'good_quantity' => $inspected ? $units - $bad : null,
                    'damaged_quantity' => $inspected ? $bad - $missing : null,
                    'missing_quantity' => $inspected ? $missing : null,
                    'over_returned_quantity' => $inspected ? 0 : null,
                ];

                if (isset($f['picked_up_at'])) {
                    $this->move($f['picked_up_at'], $itemId, -$units, 'pickup', 'Picked up by the student', 'borrow_request', $id, $code, $this->custodian);
                }
                if ($inspected && $units - $bad > 0) {
                    $this->move($f['returned_at'], $itemId, $units - $bad, 'return', 'Returned in good condition', 'borrow_request', $id, $code, $this->custodian);
                }
                if ($bad) {
                    $cases[] = $r['case'] + compact('id', 'code', 'item', 'student', 'notes', 'dueBack') + ['openedAt' => $f['returned_at']];
                }
            }

            $event = function (string $name, ?User $by, ?Carbon $at, ?array $meta = null) use (&$events, $id) {
                if ($at) {
                    $events[] = [
                        'borrow_request_id' => $id,
                        'event' => $name,
                        'actor_id' => $by?->id,
                        'actor_name' => $by ? $this->name($by) : null,
                        'actor_role' => $by?->role,
                        'metadata' => $meta ? json_encode($meta) : null,
                        'occurred_at' => $this->utc($at),
                    ];
                }
            };
            $event('submitted', $student, $r['submitted']);
            $event('rejected', $instructor, $f['rejected_at'] ?? null);
            $event('cancelled', $student, $f['cancelled_at'] ?? null);
            $event('approved', $instructor, $f['approved_at'] ?? null);
            $event('ready_for_pickup', $this->custodian, $f['released_at'] ?? null);
            $event('expired', null, $f['expired_at'] ?? null);
            $event('picked_up', $this->custodian, $f['picked_up_at'] ?? null);
            $event('overdue_notice', null, $f['overdue_notice_sent_at'] ?? null, ['daysOverdue' => OverdueEnforcement::GRACE_DAYS]);
            if ($r['status'] === 'pending_return') {
                $event('return_initiated', $student, $f['returned_at']);
            } elseif ($inspected) {
                $event('inspected', $this->custodian, $f['returned_at'], ['outcome' => $r['case'] ? 'item_issue' : 'returned']);
            }
            $event('resolved', $this->custodian, $f['resolved_at'] ?? null);
        }

        $this->insert('borrow_request_items', $lines);
        $this->insert('borrow_request_events', $events);
        $this->writeCases($cases);
    }

    private function writeCases(array $cases): void
    {
        $ratio = ReplacementObligation::DEFAULT_RATIO;
        $references = $this->receiptReferences(array_filter(array_column($cases, 'receivedAt')));
        $events = [];

        foreach ($cases as $i => $c) {
            $price = $c['item']->unit_price !== null ? (float) $c['item']->unit_price : null;
            $settled = $c['pieces'] >= $ratio;
            $reference = $references[$i] ?? null;

            $id = DB::table('replacement_obligations')->insertGetId([
                'borrow_request_id' => $c['id'],
                'student_id' => $c['student']->id,
                'item_id' => $c['item']->id,
                'item_name' => $c['item']->name,
                'item_category' => $c['item']->category,
                'quantity' => 1,
                'ratio' => $ratio,
                'unit_price' => $price,
                'type' => $c['type'],
                'status' => $settled ? 'replaced' : 'pending',
                'amount' => $ratio,
                'amount_paid' => $c['pieces'],
                'surplus_quantity' => 0,
                'resolution_type' => 'replacement',
                'resolution_date' => $settled ? $this->utc($c['receivedAt']) : null,
                'resolution_notes' => $settled ? 'Replaced with new units of the same kind.' : null,
                'payment_reference' => $reference,
                'incident_date' => $this->utc($c['openedAt']),
                'incident_notes' => $c['notes'],
                'due_date' => $c['dueBack'],
                'created_by' => $this->custodian->id,
                'updated_by' => $c['receivedAt'] ? $this->custodian->id : null,
                'created_at' => $this->utc($c['openedAt']),
                'updated_at' => $this->utc($c['receivedAt'] ?? $c['openedAt']),
            ]);
            $this->written['replacement_obligations'][] = $id;

            $by = [
                'obligation_id' => $id, 'actor_id' => $this->custodian->id,
                'actor_name' => $this->name($this->custodian), 'actor_role' => $this->custodian->role,
            ];
            $events[] = $by + [
                'type' => 'opened', 'quantity' => 1, 'unit_price' => $price, 'total_value' => null, 'old_value' => null,
                'new_value' => (string) $ratio, 'note' => $c['notes'], 'reference' => null, 'created_at' => $this->utc($c['openedAt']),
            ];
            if ($c['receivedAt']) {
                $events[] = $by + [
                    'type' => 'received', 'quantity' => $c['pieces'], 'unit_price' => $price,
                    'total_value' => $price !== null ? round($price * $c['pieces'], 2) : null, 'old_value' => '0',
                    'new_value' => (string) $c['pieces'], 'note' => $settled ? 'Replaced with new units of the same kind.' : null,
                    'reference' => $reference, 'created_at' => $this->utc($c['receivedAt']),
                ];
                $this->move($c['receivedAt'], $c['item']->id, $c['pieces'], 'replacement_received',
                    "Replacement received for a {$c['type']} item · {$reference}", 'replacement', $id, $c['code'], $this->custodian);
            }
        }

        usort($events, fn ($a, $b) => $a['created_at'] <=> $b['created_at']);
        $this->insert('replacement_obligation_events', $events);
    }

    /**
     * RPL-<year>-<running number> for each receipt, in date order, after the
     * numbers already used.
     *
     * @param  array<int, Carbon>  $receivedAt
     * @return array<int, string>
     */
    private function receiptReferences(array $receivedAt): array
    {
        uasort($receivedAt, fn ($a, $b) => $a <=> $b);
        $next = [];
        $references = [];
        foreach ($receivedAt as $i => $at) {
            $prefix = 'RPL-' . $at->copy()->utc()->year . '-';
            $next[$prefix] ??= 1 + DB::table('replacement_obligation_events')->where('reference', 'like', $prefix . '%')
                ->pluck('reference')->map(fn ($r) => (int) substr($r, strlen($prefix)))->max();
            $references[$i] = $prefix . str_pad((string) $next[$prefix]++, 4, '0', STR_PAD_LEFT);
        }
        return $references;
    }

    private function writeWalkIns(): void
    {
        $lines = [];
        foreach ($this->walkIns as $n => $w) {
            $student = $this->people[$w['studentId']];
            $reference = sprintf('W-SMPL%03d', $n + 1);
            $returned = $w['returned'];

            $id = DB::table('walk_in_transactions')->insertGetId([
                'reference' => $reference,
                'student_id' => $student->id,
                'student_name' => $this->name($student),
                'student_identifier' => (string) $student->id,
                'email' => $student->email,
                'class_code' => $w['class']['code'],
                'purpose' => $w['purpose'],
                'usage_location' => 'school',
                'borrow_date' => $this->utc($w['out']),
                'return_date' => $this->utc($w['due']),
                'status' => $returned ? 'returned' : 'borrowed',
                'returned_at' => $this->utc($returned),
                'returned_by' => $returned ? $this->custodian->id : null,
                'created_by' => $this->custodian->id,
                'created_at' => $this->utc($w['out']),
                'updated_at' => $this->utc($returned ?? $w['out']),
            ]);
            $this->written['walk_in_transactions'][] = $id;

            foreach ($w['lines'] as $itemId => $units) {
                $lines[] = [
                    'walk_in_transaction_id' => $id,
                    'item_id' => $itemId,
                    'name' => $this->items[$itemId]->name,
                    'category' => $this->items[$itemId]->category,
                    'quantity' => $units,
                    'inspection_status' => $returned ? 'good' : null,
                ];
                $this->move($w['out'], $itemId, -$units, 'walk_in_out', "Walk-in borrowing for {$this->name($student)}", 'walk_in', $id, $reference, $this->custodian);
                if ($returned) {
                    $this->move($returned, $itemId, $units, 'walk_in_return', "Walk-in return {$reference}: {$this->name($student)}", 'walk_in', $id, $reference, $this->custodian);
                }
            }
        }
        $this->insert('walk_in_transaction_items', $lines);
    }

    private function writeDonations(): void
    {
        foreach ($this->deeds as $n => $d) {
            $student = $this->people[$d['studentId']];
            // Named as samples, so they never use up a real deed number.
            $reference = sprintf('SAMPLE-%s-%03d', $d['at']->format('Y'), $n + 1);
            $at = $this->utc($d['at']);
            $note = "Sample record for demonstration. Class donation from {$d['class']['code']}.";

            $deedId = DB::table('donation_deeds')->insertGetId([
                'reference' => $reference,
                'representative_name' => $this->name($student),
                'submitter_email' => $student->email,
                'student_id' => $student->id,
                'program' => 'BSHM',
                'date_donated' => $d['at']->toDateString(),
                'declared_total' => collect($d['lines'])->sum(fn ($l) => $l[0] * $l[1]),
                'notes' => $note,
                'files' => json_encode([]),
                'submitted_at' => $at,
                'encoded_by' => $this->custodian->id,
                'created_at' => $at,
                'updated_at' => $at,
            ]);
            $this->written['donation_deeds'][] = $deedId;

            $line = 0;
            foreach ($d['lines'] as $itemId => [$units, $cost]) {
                $receipt = sprintf('%s-%02d', $reference, ++$line);
                $id = DB::table('donations')->insertGetId([
                    'receipt_number' => $receipt,
                    'donor_name' => $this->name($student),
                    'item_name' => $this->items[$itemId]->name,
                    'quantity' => $units,
                    'unit' => 'pcs',
                    'purpose' => 'Item donation to CHTM laboratory',
                    'date' => $at,
                    'notes' => $note,
                    'inventory_action' => 'add_to_existing',
                    'inventory_item_id' => $itemId,
                    'created_by' => $this->custodian->id,
                    'unit_cost' => $cost,
                    'deed_status' => 'pending',
                    'deed_id' => $deedId,
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
                $this->written['donations'][] = $id;
                $this->move($d['at'], $itemId, $units, 'donation', 'Donation received', 'donation', $id, $receipt, $this->custodian);
            }
        }
    }

    private function move(Carbon $at, int $itemId, int $change, string $type, string $reason, string $sourceType, ?int $sourceId, ?string $label, User $by): void
    {
        $this->moves[] = compact('at', 'itemId', 'change', 'type', 'reason', 'sourceType', 'sourceId', 'label', 'by');
    }

    /**
     * Writes the stock ledger in date order. Each item's running count starts
     * from its real count, so the last row equals what the item is left with.
     * Units go out of the school's own stock first, then donated stock, as in
     * StockLedger::apply().
     */
    private function writeLedger(): void
    {
        usort($this->moves, fn ($a, $b) => $a['at'] <=> $b['at']);

        $counts = [];
        $rows = [];
        foreach ($this->moves as $m) {
            $item = $this->items[$m['itemId']];
            [$q, $d] = $counts[$item->id] ?? [(int) $item->quantity, (int) $item->donations];
            [$newQ, $newD] = [$q, $d];
            if ($m['change'] >= 0) {
                $m['type'] === 'donation' ? $newD += $m['change'] : $newQ += $m['change'];
            } else {
                $fromQ = min(-$m['change'], max(0, $q));
                $newQ = $q - $fromQ;
                $newD = $d - (-$m['change'] - $fromQ);
                if ($newD < 0) {
                    throw new \LogicException("Sample data would lend more of item {$item->id} than there is.");
                }
            }
            $counts[$item->id] = [$newQ, $newD];

            $at = $this->utc($m['at']);
            $row = [
                'item_id' => $item->id,
                'item_name' => $item->name,
                'type' => $m['type'],
                'change' => $m['change'],
                'quantity_before' => $q,
                'quantity_after' => $newQ,
                'donations_before' => $d,
                'donations_after' => $newD,
                'shortfall' => 0,
                'reason' => $m['reason'],
                'source_type' => $m['sourceType'],
                'source_id' => $m['sourceId'] !== null ? (string) $m['sourceId'] : null,
                'source_label' => $m['label'],
                'user_id' => $m['by']->id,
                'user_name' => $this->name($m['by']),
                'created_at' => $at,
            ];

            if (!in_array($m['type'], ['adjustment', 'walk_in_out', 'walk_in_return'], true)) {
                $rows[] = $row;
                continue;
            }

            // Deliberate changes are also in the activity log, which the
            // variance report reads (StockLedger::VARIANCE_LOGGED).
            $this->insert('stock_movements', $rows);
            $rows = [];
            $movementId = DB::table('stock_movements')->insertGetId($row);
            $changes = [];
            if ($newQ !== $q) $changes[] = ['field' => 'quantity', 'oldValue' => $q, 'newValue' => $newQ];
            if ($newD !== $d) $changes[] = ['field' => 'donations', 'oldValue' => $d, 'newValue' => $newD];
            $this->written['inventory_history'][] = DB::table('inventory_history')->insertGetId([
                'action' => 'item_updated',
                'entity_type' => 'item',
                'entity_id' => $item->id,
                'entity_name' => $item->name,
                'user_id' => $m['by']->id,
                'user_name' => $this->name($m['by']),
                'user_role' => $m['by']->role,
                'changes' => json_encode($changes),
                'metadata' => json_encode([
                    'adjustment' => ['type' => $m['change'] > 0 ? 'add' : 'subtract', 'reason' => $m['reason']],
                    'stockMovementId' => $movementId,
                ]),
                'timestamp' => $at,
            ]);
            if ($m['type'] === 'adjustment') {
                $this->written['stock_movements'][] = $movementId;
            }
        }
        $this->insert('stock_movements', $rows);

        $now = $this->utc($this->now);
        foreach ($counts as $id => [$q, $d]) {
            DB::table('inventory_items')->where('id', $id)->update(['quantity' => $q, 'donations' => $d, 'updated_at' => $now]);
        }
    }

    private function insert(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function utc(?Carbon $at): ?string
    {
        return $at?->copy()->utc()->toDateTimeString();
    }

    private function name(User $user): string
    {
        return trim("{$user->first_name} {$user->last_name}");
    }
}

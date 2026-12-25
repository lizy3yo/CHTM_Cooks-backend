<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\User;
use App\Services\BorrowRequestExpiry;
use App\Services\InventoryVariance;
use App\Services\OverdueEnforcement;
use App\Services\SampleData;
use App\Services\SampleDataBuilder;
use App\Services\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The sample data switch and the reset: samples follow the app's own rules on
 * any day and hour, the reports add up to the records, switching off puts
 * everything back exactly, and a reset clears activity but keeps the setup.
 */
class SystemDataTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'Asia/Manila';

    private User $superadmin;
    private User $admin;
    private User $custodian;
    private User $instructor;
    private User $demo;
    private User $realStudent;
    private int $classId;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        // A Tuesday afternoon in the first semester.
        $this->at('2026-10-13 14:20');
        $this->college();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function at(string $manila): void
    {
        Carbon::setTestNow(Carbon::parse($manila, self::TZ)->utc());
    }

    /** Staff, 6 classes of 25 students and 60 items, all set up long ago. */
    private function college(): void
    {
        $long = Carbon::parse('2025-01-06 02:00:00')->toDateTimeString();
        $user = fn (string $role, string $email, array $extra = []) => User::factory()->create([
            'role' => $role, 'email' => $email, 'is_active' => true, 'password' => Hash::make('Secret#12345'),
            'created_at' => $long, 'updated_at' => $long,
        ] + $extra);

        $this->superadmin = $user('superadmin', 'superadmin@gmail.com');
        $this->admin = $user('admin', 'admin@gmail.com');
        $this->custodian = $user('custodian', 'custodian@gmail.com');
        $this->instructor = $user('instructor', 'instructor@gmail.com');
        $this->demo = $user('student', SampleDataBuilder::DEMO_STUDENT_EMAIL, ['last_login' => now(), 'enrollment_status' => 'Officially Enrolled']);
        $this->realStudent = $user('student', 'real@gordoncollege.edu.ph', ['last_login' => now(), 'enrollment_status' => 'Officially Enrolled']);

        $n = 0;
        foreach (['First', 'First', 'First', 'Second', 'Second', 'Second'] as $i => $semester) {
            $classId = DB::table('class_codes')->insertGetId([
                'code' => "HPC10{$i}-1A", 'course_code' => "HPC 10{$i}", 'course_name' => 'Kitchen (Lab)', 'section' => '1A',
                'academic_year' => '2026-2027', 'semester' => $semester, 'max_enrollment' => 45,
                'is_active' => true, 'is_archived' => false, 'created_at' => $long, 'updated_at' => $long,
            ]);
            if ($i === 0) $this->classId = $classId;
            DB::table('class_code_instructor')->insert(['class_code_id' => $classId, 'user_id' => $this->instructor->id]);
            $students = [];
            for ($s = 0; $s < 25; $s++) {
                $students[] = $user('student', sprintf('2026%05d@gordoncollege.edu.ph', ++$n), [
                    'last_login' => null, 'enrollment_status' => 'Officially Enrolled',
                ])->id;
            }
            foreach ([...$students, $this->demo->id, $this->realStudent->id] as $id) {
                DB::table('class_code_student')->insert(['class_code_id' => $classId, 'user_id' => $id]);
            }
        }

        for ($i = 1; $i <= 60; $i++) {
            $quantity = 3 + $i % 20;
            $donated = $i % 7 === 0 ? 4 : 0;
            DB::table('inventory_items')->insert([
                'name' => "Item {$i}", 'category' => 'Tools', 'tools_or_equipment' => 'Tools', 'quantity' => $quantity, 'donations' => $donated,
                'eom_count' => $quantity + $donated, 'unit_price' => $i % 3 ? $i * 10 : null, 'max_quantity_per_request' => $i % 4 ? null : 2,
                'created_by' => $this->custodian->id, 'created_at' => $long, 'updated_at' => $long,
            ]);
        }
    }

    /** Id of the nth item: databases do not all number them from 1. */
    private function item(int $n): int
    {
        return (int) DB::table('inventory_items')->where('name', "Item {$n}")->value('id');
    }

    private function auth(User $user): array
    {
        return ['Authorization' => 'Bearer ' . JwtHelper::sign(['userId' => $user->id], env('JWT_SECRET'))];
    }

    private function send(User $as, string $method, string $url, array $body = [])
    {
        $key = base64_decode(env('API_ENCRYPTION_KEY'));
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode((object) $body), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        $this->app['auth']->forgetGuards();
        return $this->json($method, $url, $method === 'GET' ? [] : [
            'payload' => base64_encode($cipher), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'timestamp' => time(),
        ], $this->auth($as));
    }

    private function body($response): array
    {
        $data = $response->json();
        if (!isset($data['payload'])) return $data;
        return json_decode(openssl_decrypt(
            base64_decode($data['payload']), 'aes-256-gcm', base64_decode(env('API_ENCRYPTION_KEY')),
            OPENSSL_RAW_DATA, base64_decode($data['iv']), base64_decode($data['tag'])
        ), true);
    }

    private function stock(): array
    {
        return DB::table('inventory_items')->orderBy('id')->get(['id', 'quantity', 'donations', 'eom_count', 'stock_discrepancy'])
            ->map(fn ($i) => array_map('intval', (array) $i))->all();
    }

    private const ACTIVITY = [
        'borrow_requests', 'borrow_request_items', 'borrow_request_events', 'walk_in_transactions', 'walk_in_transaction_items',
        'replacement_obligations', 'replacement_obligation_events', 'donations', 'donation_deeds', 'stock_movements',
        'inventory_history', 'notifications', 'sample_records',
    ];

    /** Every activity row, so "exactly as before" means every column. */
    private function activity(): array
    {
        return collect(self::ACTIVITY)->mapWithKeys(fn ($t) => [$t => DB::table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all()])->all();
    }

    /** A real request by a real student, through the API, up to being out with them. */
    private function realLoan(int $itemId, int $units): int
    {
        $day = Carbon::now(self::TZ)->addDays(2)->toDateString();
        $id = $this->body($this->send($this->realStudent, 'POST', '/api/borrow-requests', [
            'classCodeId' => $this->classId, 'purpose' => 'Real practical', 'borrowDate' => "{$day}T08:00", 'returnDate' => "{$day}T17:00",
            'items' => [['itemId' => $itemId, 'quantity' => $units]],
        ])->assertStatus(201))['id'];
        $this->send($this->instructor, 'POST', "/api/borrow-requests/{$id}/approve")->assertOk();
        $this->send($this->custodian, 'POST', "/api/borrow-requests/{$id}/release")->assertOk();
        $this->send($this->custodian, 'POST', "/api/borrow-requests/{$id}/pickup")->assertOk();
        return (int) $id;
    }

    private function local(?string $utc): ?Carbon
    {
        return $utc ? Carbon::parse($utc, 'UTC')->timezone(self::TZ) : null;
    }

    // ── The samples follow the rules, whenever they are switched on ─────────

    public static function moments(): array
    {
        return [
            'weekday afternoon' => ['2026-10-13 14:20'],
            'just after midnight' => ['2026-10-14 00:04'],
            'before the lab opens' => ['2026-10-14 06:30'],
            'late evening' => ['2026-10-14 23:40'],
            'Saturday in the holidays' => ['2026-12-26 09:15'],
            'Sunday' => ['2026-11-15 10:00'],
            'Monday' => ['2026-11-16 08:10'],
            'first day of a month' => ['2027-03-01 11:00'],
            'end of August' => ['2026-08-31 16:45'],
        ];
    }

    #[DataProvider('moments')]
    public function test_samples_follow_the_apps_rules(string $moment): void
    {
        $this->at($moment);
        $before = $this->stock();
        SampleData::load($this->superadmin);

        $now = Carbon::now();
        $today = Carbon::now(self::TZ)->startOfDay();
        $requests = DB::table('borrow_requests')->orderBy('id')->get();
        $lines = DB::table('borrow_request_items')->get()->groupBy('borrow_request_id');
        $events = DB::table('borrow_request_events')->orderBy('id')->get()->groupBy('borrow_request_id');

        // Every stage has its work waiting.
        $by = $requests->countBy('status');
        $this->assertSame(8, $by['pending_instructor']);
        $this->assertSame(6, $by['approved_instructor']);
        $this->assertSame(5, $by['ready_for_pickup']);
        $this->assertSame(4 + 2 + 1, $by['borrowed']);
        $this->assertSame(2, $by['pending_return']);
        $this->assertSame(4, $by['missing']);
        $this->assertSame(4, DB::table('replacement_obligations')->where('status', 'pending')->count());
        $this->assertSame(3, DB::table('walk_in_transactions')->where('status', 'borrowed')->count());
        $this->assertSame(3, \App\Models\BorrowRequest::overdue()->count());
        $this->assertGreaterThan(250, $requests->count());
        $this->assertGreaterThanOrEqual(6, $requests->map(fn ($r) => $this->local($r->created_at)->format('Y-m'))->unique()->count());

        $enrolled = DB::table('class_code_student')->get()->map(fn ($e) => "{$e->class_code_id}:{$e->user_id}")->flip();
        $perStudent = [];
        foreach ($requests as $r) {
            $code = "request {$r->id} ({$r->status})";
            $placed = $this->local($r->created_at);
            $pickup = $this->local($r->borrow_date);
            $due = $this->local($r->return_date);

            $ahead = (int) $placed->copy()->startOfDay()->diffInDays($pickup->copy()->startOfDay());
            $this->assertContains($ahead, [2, 3], "{$code} booked {$ahead} days ahead");
            $this->assertGreaterThanOrEqual(8, $pickup->hour, $code);
            $this->assertTrue($pickup->lt($due) && $pickup->isSameDay($due), "{$code} is due the same day");
            $this->assertTrue($enrolled->has("{$r->class_code_id}:{$r->student_id}"), "{$code} is for the student's own class");
            $this->assertNotEmpty($lines[$r->id] ?? [], $code);

            // Steps happened in order, and none is in the future.
            $steps = collect($events[$r->id])->pluck('occurred_at')->map(fn ($t) => Carbon::parse($t));
            foreach ($steps as $i => $at) {
                $this->assertTrue($at->lte($now), "{$code}: step in the future");
                if ($i) $this->assertTrue($at->gte($steps[$i - 1]), "{$code}: {$events[$r->id][$i]->event} came before the step it follows");
            }

            $closed = $r->resolved_at ?? $r->rejected_at ?? $r->cancelled_at ?? $r->expired_at
                ?? ($r->status === 'returned' ? $r->returned_at : null);
            $perStudent[$r->student_id][] = [Carbon::parse($r->created_at), $closed ? Carbon::parse($closed) : null, $code];
        }

        foreach ($requests->where('status', 'pending_instructor') as $r) {
            $this->assertTrue($this->local($r->created_at)->isSameDay($today), 'waiting requests were placed today');
        }
        foreach ($requests->whereIn('status', ['ready_for_pickup', 'pending_return']) as $r) {
            $this->assertTrue($this->local($r->borrow_date)->isSameDay($today));
        }
        $outToday = $requests->where('status', 'borrowed')->filter(fn ($r) => Carbon::parse($r->return_date)->gt($now));
        $this->assertCount(4, $outToday);
        foreach ($outToday as $r) {
            $this->assertTrue($this->local($r->borrow_date)->isSameDay($today) && $this->local($r->return_date)->isSameDay($today));
        }

        // One request at a time.
        foreach ($perStudent as $periods) {
            usort($periods, fn ($a, $b) => $a[0] <=> $b[0]);
            for ($i = 1; $i < count($periods); $i++) {
                $this->assertNotNull($periods[$i - 1][1], "{$periods[$i][2]} placed while {$periods[$i - 1][2]} was open");
                $this->assertTrue($periods[$i][0]->gte($periods[$i - 1][1]), "{$periods[$i][2]} overlaps {$periods[$i - 1][2]}");
            }
        }

        // Every pickup and return is in the ledger, and each item's ledger
        // runs unbroken from its old count to its new one.
        $ledger = DB::table('stock_movements')->orderBy('created_at')->orderBy('id')->get();
        foreach ($requests->whereNotNull('picked_up_at') as $r) {
            $out = -$ledger->where('type', 'pickup')->where('source_id', (string) $r->id)->sum('change');
            $this->assertEquals($lines[$r->id]->sum('quantity'), $out);
            $good = $r->status === 'borrowed' || $r->status === 'pending_return' ? 0 : $lines[$r->id]->sum('good_quantity');
            $this->assertEquals($good, $ledger->where('type', 'return')->where('source_id', (string) $r->id)->sum('change'));
        }
        $running = collect($before)->mapWithKeys(fn ($i) => [$i['id'] => [$i['quantity'], $i['donations']]])->all();
        foreach ($ledger->sortBy([['created_at', 'asc'], ['id', 'asc']]) as $m) {
            $this->assertSame($running[$m->item_id], [(int) $m->quantity_before, (int) $m->donations_before], "ledger row {$m->id} continues the count");
            $running[$m->item_id] = [(int) $m->quantity_after, (int) $m->donations_after];
            $this->assertGreaterThanOrEqual(0, min($running[$m->item_id]));
        }
        foreach ($this->stock() as $item) {
            $this->assertSame($running[$item['id']], [$item['quantity'], $item['donations']]);
        }

        // The variance report finds nothing it cannot explain.
        $this->assertSame([], InventoryVariance::report(Carbon::now()->format('Y-m'))['unexplained']);

        // The app's own sweeps agree with the samples: nothing expires or gets a notice.
        BorrowRequestExpiry::sweep();
        $this->assertSame(0, OverdueEnforcement::sweep());
        $this->assertSame($by['expired'] ?? 0, DB::table('borrow_requests')->where('status', 'expired')->count());

        SampleData::remove($this->superadmin);
        $this->assertSame($before, $this->stock());
        $this->assertSame(0, DB::table('borrow_requests')->count());
    }

    public function test_the_demo_student_has_history_and_can_place_a_request(): void
    {
        SampleData::load($this->superadmin);
        $this->assertSame(['returned'], DB::table('borrow_requests')->where('student_id', $this->demo->id)->distinct()->pluck('status')->all());
        $this->assertGreaterThanOrEqual(3, DB::table('borrow_requests')->where('student_id', $this->demo->id)->count());

        $day = Carbon::now(self::TZ)->addDays(2)->toDateString();
        $this->send($this->demo, 'POST', '/api/borrow-requests', [
            'classCodeId' => $this->classId, 'purpose' => 'Live demo', 'borrowDate' => "{$day}T08:00", 'returnDate' => "{$day}T17:00",
            'items' => [['itemId' => $this->item(19), 'quantity' => 1]],
        ])->assertStatus(201);
    }

    public function test_no_one_is_emailed(): void
    {
        Mail::fake();
        SampleData::load($this->superadmin);
        $sampleStudents = DB::table('borrow_requests')->where('student_id', '!=', $this->demo->id)->pluck('student_id');
        $this->assertSame(0, User::whereIn('id', $sampleStudents)->whereNotNull('last_login')->count());
        $this->assertSame(0, DB::table('notifications')->count());
        Mail::assertNothingOutgoing();
    }

    // ── The reports add up to the records ───────────────────────────────────

    public function test_report_figures_match_a_separate_count_of_the_records(): void
    {
        SampleData::load($this->superadmin);

        foreach (['week' => Carbon::now()->subDays(7)->startOfDay(), 'month' => Carbon::now()->startOfMonth(), 'semester' => Carbon::now()->subMonths(6)->startOfDay()] as $period => $from) {
            $report = $this->body($this->send($this->superadmin, 'GET', "/api/reports/analytics?period={$period}")->assertOk());
            $start = Carbon::parse($report['meta']['from'])->utc()->toDateTimeString();
            $end = Carbon::parse($report['meta']['to'])->utc()->toDateTimeString();
            $in = fn (string $table, string $column) => DB::table($table)->whereBetween($column, [$start, $end]);

            $requests = $in('borrow_requests', 'created_at')->get();
            $this->assertNotEmpty($requests, $period);
            $this->assertSame($requests->count(), array_sum(array_column($report['borrowRequests']['requestsOverTime'], 'count')), "{$period}: requests over time");

            $breakdown = $report['borrowRequests']['statusBreakdown'];
            $counted = isset($breakdown[0]) ? array_column($breakdown, 'count', 'status') : $breakdown;
            foreach ($requests->countBy('status') as $status => $count) {
                $this->assertSame($count, (int) ($counted[$status] ?? 0), "{$period}: {$status}");
            }

            $this->assertSame(\App\Models\BorrowRequest::overdue()->count(), $report['borrowRequests']['overdueCount']);

            // "Approval to pickup" and "Kept by the student" meet at the pickup.
            $wait = $requests->whereNotNull('returned_at')->avg(fn ($r) => Carbon::parse($r->approved_at)->diffInSeconds(Carbon::parse($r->picked_up_at), true) / 3600);
            $this->assertEqualsWithDelta($wait, $report['borrowRequests']['turnaround']['avgReleaseHours'], 0.06, "{$period}: hours to pickup");
            $kept = $requests->whereNotNull('returned_at')->avg(fn ($r) => Carbon::parse($r->picked_up_at)->diffInSeconds(Carbon::parse($r->returned_at), true) / 3600);
            $this->assertEqualsWithDelta($kept, $report['borrowRequests']['turnaround']['avgReturnHours'], 0.06, "{$period}: hours kept");

            $walkIns = $in('walk_in_transactions', 'borrow_date')->get();
            $this->assertSame($walkIns->count(), $report['walkIns']['summary']['total'], "{$period}: walk-ins");
            $this->assertSame($walkIns->where('status', 'borrowed')->count(), $report['walkIns']['summary']['out']);

            $cases = DB::table('replacement_obligations')->get();
            $this->assertSame($cases->count(), $report['replacement']['summary']['totalObligations']);
            $this->assertSame($cases->where('status', 'pending')->count(), $report['replacement']['summary']['pendingCount']);
            $this->assertEquals($cases->where('status', 'pending')->sum(fn ($c) => $c->amount - $c->amount_paid), $report['replacement']['summary']['totalItemsPending']);
            $this->assertEquals($cases->where('status', 'replaced')->sum('amount_paid'), $report['replacement']['summary']['totalItemsReplaced']);
        }

        // This month's Over and Under, from the records behind them.
        $month = InventoryVariance::report(Carbon::now()->format('Y-m'));
        $start = Carbon::now()->startOfMonth()->toDateTimeString();
        $over = DB::table('donations')->where('created_at', '>=', $start)->sum('quantity')
            + DB::table('stock_movements')->where('type', 'adjustment')->where('created_at', '>=', $start)->where('change', '>', 0)->sum('change')
            + DB::table('replacement_obligations')->where('updated_at', '>=', $start)->get()->sum(fn ($o) => max(0, $o->amount_paid - $o->quantity));
        $this->assertEquals($over, $month['summary']['overUnits']);

        $out = DB::table('borrow_request_items')->whereIn('borrow_request_id', DB::table('borrow_requests')->whereIn('status', ['borrowed', 'pending_return'])->pluck('id'))->sum('quantity')
            + DB::table('walk_in_transaction_items')->whereIn('walk_in_transaction_id', DB::table('walk_in_transactions')->where('status', 'borrowed')->pluck('id'))->sum('quantity')
            + DB::table('replacement_obligations')->where('status', 'pending')->get()->sum(fn ($o) => max(0, $o->quantity - $o->amount_paid));
        $this->assertEquals($out, $month['summary']['underOpenUnits']);
    }

    // ── Switching off ───────────────────────────────────────────────────────

    public function test_switching_off_removes_only_the_samples_even_after_people_worked_on_them(): void
    {
        $real = $this->realLoan($this->item(12), 2);
        StockLedger::move($this->item(30), 2, 'adjustment', ['reason' => 'Real purchase', 'sourceType' => 'manual', 'user' => $this->custodian]);
        InventoryVariance::closeDue();
        $stock = $this->stock();
        $activity = $this->activity();

        $this->send($this->superadmin, 'POST', '/api/system-data/sample')->assertOk();
        $first = fn (string $status) => DB::table('borrow_requests')->where('id', '!=', $real)->where('status', $status)->orderBy('id')->value('id');

        // The audience works through the lists.
        $id = $first('pending_instructor');
        $this->send($this->instructor, 'POST', "/api/borrow-requests/{$id}/approve")->assertOk();
        $this->send($this->custodian, 'POST', "/api/borrow-requests/{$id}/release")->assertOk();
        $this->send($this->custodian, 'POST', "/api/borrow-requests/{$id}/pickup")->assertOk();
        $line = DB::table('borrow_request_items')->where('borrow_request_id', $id)->get();
        $this->send($this->custodian, 'POST', "/api/borrow-requests/{$id}/inspect-items", ['items' => $line->map(fn ($l, $i) => [
            'itemId' => $l->item_id, 'status' => $i ? 'good' : 'damaged', 'damagedQuantity' => $i ? 0 : 1, 'missingQuantity' => 0, 'additionalReturned' => $i === 1 ? 2 : 0,
        ])->all()])->assertOk();
        $case = DB::table('replacement_obligations')->where('borrow_request_id', $id)->value('id');
        $this->assertNotNull($case);
        $this->send($this->custodian, 'PATCH', "/api/replacement-obligations/{$case}", ['resolutionType' => 'replacement', 'amountPaid' => 5])->assertOk();
        $this->send($this->custodian, 'POST', '/api/borrow-requests/' . $first('ready_for_pickup') . '/pickup')->assertOk();
        $this->send($this->instructor, 'POST', '/api/borrow-requests/' . $first('pending_instructor') . '/reject', ['reason' => 'Not today', 'rejectReason' => 'Not today']);

        $walkIn = DB::table('walk_in_transactions')->where('status', 'borrowed')->first();
        $items = DB::table('walk_in_transaction_items')->where('walk_in_transaction_id', $walkIn->id)->get();
        $this->send($this->custodian, 'POST', "/api/walk-in-transactions/{$walkIn->reference}/return", ['items' => $items->map(fn ($l) => [
            'itemId' => (string) $l->item_id, 'inspectionStatus' => 'missing', 'replacementQuantity' => 1,
        ])->all()])->assertOk();

        $donation = DB::table('donations')->orderByDesc('id')->first();
        $this->send($this->custodian, 'PATCH', "/api/donations/{$donation->id}", ['quantity' => 3]);
        $this->assertGreaterThan(0, DB::table('notifications')->count());

        $this->send($this->superadmin, 'DELETE', '/api/system-data/sample')->assertOk();

        $this->assertSame($stock, $this->stock());
        $this->assertEquals($activity, $this->activity());
        $this->assertFalse(SampleData::isOn());
    }

    public function test_real_activity_during_the_demo_stays(): void
    {
        $before = $this->stock();
        SampleData::load($this->superadmin);
        $real = $this->realLoan($this->item(12), 2);
        SampleData::remove($this->superadmin);

        $this->assertSame([$real], DB::table('borrow_requests')->pluck('id')->all());
        $this->assertSame(1, DB::table('stock_movements')->count());
        foreach ($this->stock() as $i => $item) {
            $this->assertSame(
                $before[$i]['quantity'] + $before[$i]['donations'] - ($item['id'] === $this->item(12) ? 2 : 0),
                $item['quantity'] + $item['donations'],
                "item {$item['id']}"
            );
            $this->assertSame($before[$i]['eom_count'], $item['eom_count']);
        }
    }

    public function test_a_month_closing_while_samples_are_on_does_not_change_the_starting_counts(): void
    {
        InventoryVariance::closeDue();
        $before = $this->stock();
        SampleData::load($this->superadmin);

        $this->at('2026-11-02 09:00');
        $this->assertTrue(InventoryVariance::closeDue());
        $this->assertSame([], InventoryVariance::report('2026-11')['unexplained']);

        SampleData::remove($this->superadmin);
        $this->assertSame($before, $this->stock());
        $this->assertSame([], InventoryVariance::report('2026-11')['unexplained']);
    }

    public function test_the_switch_works_repeatedly_and_refuses_twice_in_a_row(): void
    {
        $before = $this->stock();
        for ($i = 0; $i < 2; $i++) {
            $on = $this->body($this->send($this->superadmin, 'POST', '/api/system-data/sample')->assertOk());
            $this->assertTrue($on['on']);
            $this->assertSame(DB::table('borrow_requests')->count(), $on['counts']['requests']);
            $this->send($this->superadmin, 'POST', '/api/system-data/sample')->assertStatus(409);
            $this->assertFalse($this->body($this->send($this->superadmin, 'DELETE', '/api/system-data/sample')->assertOk())['on']);
        }
        $this->send($this->superadmin, 'DELETE', '/api/system-data/sample')->assertStatus(409);
        $this->assertSame($before, $this->stock());
    }

    public function test_nothing_is_written_when_samples_cannot_be_built(): void
    {
        DB::table('inventory_items')->where('id', '>', $this->item(10))->update(['archived' => true]);
        $response = $this->send($this->superadmin, 'POST', '/api/system-data/sample')->assertStatus(409);
        $this->assertStringContainsString('at least 20 items', $this->body($response)['error']);
        $this->assertSame(0, DB::table('borrow_requests')->count());
    }

    // ── Reset ───────────────────────────────────────────────────────────────

    public function test_reset_clears_activity_and_keeps_the_setup(): void
    {
        $start = $this->stock();
        $reference = json_decode(file_get_contents(database_path('seed-data/donations.json')), true)['deeds'][0]['reference'];
        $now = now()->toDateTimeString();
        $deed = fn (string $ref) => DB::table('donation_deeds')->insertGetId([
            'reference' => $ref, 'representative_name' => 'A Donor', 'date_donated' => '2025-01-10', 'files' => '[]', 'encoded_by' => $this->admin->id, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $line = fn (string $receipt, ?int $deedId) => DB::table('donations')->insertGetId([
            'receipt_number' => $receipt, 'donor_name' => 'A Donor', 'item_name' => 'Item 5', 'quantity' => 3, 'purpose' => 'Donation', 'date' => $now,
            'inventory_action' => 'add_to_existing', 'inventory_item_id' => $this->item(5), 'created_by' => $this->admin->id, 'deed_id' => $deedId, 'created_at' => '2025-01-10 01:00:00', 'updated_at' => $now,
        ]);
        $keptDeed = $deed($reference);
        $keptLine = $line('REAL-01', $keptDeed);
        $line('OTHER-01', $deed('DEED-2026-0900'));
        $line('OTHER-02', null);

        // A real loan that lost a piece, one still out, a correction, a
        // confidential release, a cart, a ticket, and samples on top.
        $this->realLoan($this->item(12), 2);
        StockLedger::move($this->item(20), 4, 'adjustment', ['reason' => 'Real purchase', 'sourceType' => 'manual', 'user' => $this->custodian]);
        StockLedger::move($this->item(21), -3, 'confidential_out', ['reason' => 'Confidential release', 'sourceType' => 'confidential', 'sourceId' => 'C-1', 'user' => $this->custodian]);
        DB::table('support_tickets')->insert(['student_id' => $this->realStudent->id, 'owner_role' => 'student', 'subject' => 'Help', 'created_at' => $now, 'updated_at' => $now]);
        // A loan from before the stock ledger: units gone, no ledger row.
        DB::table('inventory_items')->where('id', $this->item(25))->decrement('quantity', 2);
        $old = DB::table('borrow_requests')->insertGetId([
            'student_id' => $this->realStudent->id, 'class_code_id' => $this->classId, 'purpose' => 'Old loan', 'status' => 'borrowed',
            'borrow_date' => '2026-10-01 00:00:00', 'return_date' => '2026-10-01 09:00:00', 'picked_up_at' => '2026-10-01 00:10:00',
            'created_by' => $this->realStudent->id, 'created_at' => '2026-09-28 00:00:00', 'updated_at' => '2026-10-01 00:10:00',
        ]);
        DB::table('borrow_request_items')->insert(['borrow_request_id' => $old, 'item_id' => $this->item(25), 'name' => 'Item 25', 'quantity' => 2]);
        SampleData::load($this->superadmin);

        $kept = fn () => collect(['users', 'class_codes', 'class_code_student', 'class_code_instructor', 'inventory_categories'])
            ->mapWithKeys(fn ($t) => [$t => DB::table($t)->get()->map(fn ($r) => json_encode($r))->sort()->values()->all()])->all();
        $setup = $kept();
        $catalog = fn () => DB::table('inventory_items')->orderBy('id')->get(['id', 'name', 'category', 'specification', 'picture', 'unit_price', 'max_quantity_per_request', 'archived'])->all();
        $items = $catalog();
        $trail = DB::table('request_audit_events')->count();

        $preview = $this->body($this->send($this->superadmin, 'GET', '/api/system-data/reset-preview')->assertOk());
        $this->assertSame(DB::table('borrow_requests')->count(), $preview['cleared']['requests']);
        $this->assertGreaterThan(0, DB::table('borrow_requests')->count(), 'a preview changes nothing');

        $this->send($this->superadmin, 'POST', '/api/system-data/reset', ['confirm' => 'RESET', 'password' => 'Secret#12345'])->assertOk();

        foreach (['borrow_requests', 'borrow_request_items', 'borrow_request_events', 'walk_in_transactions', 'walk_in_transaction_items',
            'replacement_obligations', 'replacement_obligation_events', 'stock_movements', 'inventory_history', 'stock_counts',
            'inventory_period_closings', 'notifications', 'student_carts', 'support_tickets', 'sample_records'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame([$keptDeed], DB::table('donation_deeds')->pluck('id')->all());
        $this->assertSame([$keptLine], DB::table('donations')->pluck('id')->all());
        $this->assertEquals($setup, $kept());
        $this->assertEquals($items, $catalog());
        $this->assertGreaterThan($trail, DB::table('request_audit_events')->count(), 'the reset itself is in the audit log');

        $expected = collect($start)->mapWithKeys(fn ($i) => [$i['id'] => $i['quantity'] + $i['donations']])->all();
        $expected[$this->item(20)] += 4;
        foreach ($this->stock() as $item) {
            $this->assertSame($expected[$item['id']], $item['quantity'] + $item['donations'], "item {$item['id']}");
            $this->assertSame($expected[$item['id']], $item['eom_count']);
        }
        // What the preview promised is what happened.
        $this->assertNotEmpty($preview['stock']);
        foreach ($preview['stock'] as $row) {
            $this->assertSame($expected[(int) $row['itemId']], $row['to'], $row['name']);
        }

        // Every browser is told, so its own confidential requests go too.
        $this->assertNotNull($this->body($this->send($this->custodian, 'GET', '/api/borrow-settings')->assertOk())['dataResetAt']);

        // A clean start: reports open, and samples can be switched on again.
        $variance = InventoryVariance::report(Carbon::now()->format('Y-m'));
        $this->assertSame([0, 0], [$variance['summary']['overUnits'], $variance['summary']['underUnits']]);
        $this->send($this->superadmin, 'GET', '/api/reports/analytics?period=semester')->assertOk();
        $clean = $this->stock();
        SampleData::load($this->superadmin);
        SampleData::remove($this->superadmin);
        $this->assertSame($clean, $this->stock());
    }

    public function test_reset_needs_the_word_and_the_password(): void
    {
        $this->realLoan($this->item(12), 1);
        $this->send($this->superadmin, 'POST', '/api/system-data/reset', ['confirm' => 'reset', 'password' => 'Secret#12345'])->assertStatus(422);
        $this->send($this->superadmin, 'POST', '/api/system-data/reset', ['confirm' => 'RESET', 'password' => 'wrong'])->assertStatus(422);
        $this->send($this->superadmin, 'POST', '/api/system-data/reset', ['confirm' => 'RESET'])->assertStatus(422);
        for ($i = 0; $i < 3; $i++) {
            $this->send($this->superadmin, 'POST', '/api/system-data/reset', ['confirm' => 'RESET', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->send($this->superadmin, 'POST', '/api/system-data/reset', ['confirm' => 'RESET', 'password' => 'Secret#12345'])->assertStatus(429);
        $this->assertSame(1, DB::table('borrow_requests')->count());
    }

    public function test_only_the_superadmin_may_use_it(): void
    {
        foreach ([$this->admin, $this->custodian, $this->instructor, $this->demo] as $user) {
            foreach ([['GET', ''], ['POST', '/sample'], ['DELETE', '/sample'], ['GET', '/reset-preview'], ['GET', '/backup/borrow_requests'], ['POST', '/reset']] as [$method, $path]) {
                $this->send($user, $method, "/api/system-data{$path}", ['confirm' => 'RESET', 'password' => 'Secret#12345'])->assertStatus(403);
            }
        }
        $this->getJson('/api/system-data')->assertStatus(401);
    }

    public function test_backup_pages_through_every_row_and_refuses_other_tables(): void
    {
        SampleData::load($this->superadmin);
        $ids = [];
        $after = 0;
        do {
            $page = $this->body($this->send($this->superadmin, 'GET', "/api/system-data/backup/stock_movements?after={$after}")->assertOk());
            array_push($ids, ...array_column($page['rows'], 'id'));
            $after = $page['next'];
        } while ($after);
        $this->assertSame(DB::table('stock_movements')->orderBy('id')->pluck('id')->all(), $ids);
        $this->send($this->superadmin, 'GET', '/api/system-data/backup/users')->assertStatus(404);
    }
}

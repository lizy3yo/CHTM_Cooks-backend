<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\ReplacementObligation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The whole borrowing story through the real API, checking what the staff
 * inventory and the student catalog show after every step:
 * request -> approve -> release -> pickup -> return -> inspect, the losses
 * and their replacements, cancelled and declined requests, and walk-ins.
 */
class InventoryLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private int $classCodeId;
    private int $itemId;
    private User $studentA;
    private User $studentB;
    private User $instructor;
    private User $custodian;
    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }

        $this->studentA = $this->user('student');
        $this->studentB = $this->user('student');
        $this->instructor = $this->user('instructor');
        $this->custodian = $this->user('custodian');

        $this->classCodeId = DB::table('class_codes')->insertGetId([
            'code' => 'CK-101', 'course_code' => 'CK-101', 'course_name' => 'Kitchen Basics',
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $this->instructor->id]);
        foreach ([$this->studentA, $this->studentB] as $s) {
            DB::table('class_code_student')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $s->id]);
        }

        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Sheet Pan', 'category' => 'Bakeware', 'tools_or_equipment' => 'Equipment',
            'quantity' => 10, 'unit_price' => 250, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        // The earliest day a student can book (day after tomorrow, Manila).
        $this->day = Carbon::today('Asia/Manila')->addDays(2)->toDateString();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function auth(User $user): array
    {
        $secret = env('JWT_SECRET', 'test-secret-key-that-is-long-enough-for-jwt');
        return ['Authorization' => 'Bearer ' . JwtHelper::sign(['userId' => $user->id], $secret)];
    }

    private function encrypt(array $body): array
    {
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode((object) $body), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        return ['payload' => base64_encode($cipher), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'timestamp' => time()];
    }

    private function decrypt($response): array
    {
        $data = $response->json();
        if (!isset($data['payload'])) {
            return $data ?? [];
        }
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $plain = openssl_decrypt(base64_decode($data['payload']), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, base64_decode($data['iv']), base64_decode($data['tag']));
        return json_decode($plain, true) ?? [];
    }

    private function send(string $method, string $uri, array $body, User $as)
    {
        $this->freshControllers();
        return $this->json($method, $uri, $this->encrypt($body), $this->auth($as));
    }

    /**
     * Each real HTTP request gets new controllers; the test app keeps them,
     * so per-request caches (InventoryController::$walkInsOut) would go stale.
     */
    private function freshControllers(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }

    public function getJson($uri, array $headers = [], $options = 0)
    {
        $this->freshControllers();
        return parent::getJson($uri, $headers, $options);
    }

    /** What the staff inventory page shows for the item. */
    private function inventory(): array
    {
        $item = $this->decrypt($this->getJson("/api/inventory/items/{$this->itemId}", $this->auth($this->custodian))->assertStatus(200));
        return ['shelf' => $item['available'], 'out' => $item['released'], 'total' => $item['currentCount']];
    }

    /** How many a student can still book on a day, as the catalog shows it. */
    private function free(?string $day = null, ?User $as = null): int
    {
        $day ??= $this->day;
        $res = $this->getJson('/api/inventory/catalog?dates=' . $day, $this->auth($as ?? $this->studentB))->assertStatus(200);
        $item = collect($this->decrypt($res)['items'])->firstWhere('id', (string) $this->itemId);
        return (int) $item['availability'][$day]['free'];
    }

    private function assertCounts(int $shelf, int $out, int $total, int $free, string $step): void
    {
        $this->assertSame(['shelf' => $shelf, 'out' => $out, 'total' => $total], $this->inventory(), "Inventory after: {$step}");
        $this->assertSame($free, $this->free(), "Catalog free on the booked day after: {$step}");
    }

    private function create(User $student, int $qty)
    {
        return $this->send('POST', '/api/borrow-requests', [
            'classCodeId' => $this->classCodeId,
            'purpose' => 'Practical exam',
            'borrowDate' => $this->day . 'T08:00:00+08:00',
            'returnDate' => $this->day . 'T17:00:00+08:00',
            'items' => [['itemId' => $this->itemId, 'quantity' => $qty]],
        ], $student);
    }

    private function createdId($response): int
    {
        $data = $this->decrypt($response);
        return (int) ($data['id'] ?? $data['request']['id'] ?? $data['data']['id']);
    }

    /** Takes a new request for $qty all the way to "borrowed". */
    private function borrowed(int $qty): BorrowRequest
    {
        $id = $this->createdId($this->create($this->studentA, $qty)->assertStatus(201));
        $this->send('POST', "/api/borrow-requests/{$id}/approve", [], $this->instructor)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$id}/release", [], $this->custodian)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$id}/pickup", [], $this->custodian)->assertStatus(200);
        return BorrowRequest::findOrFail($id);
    }

    // ── a request, step by step ──────────────────────────────────────────────

    public function test_a_request_moves_the_counts_at_the_right_steps(): void
    {
        $this->assertCounts(10, 0, 10, 10, 'start');

        // Sent: an unapproved request holds nothing.
        $id = $this->createdId($this->create($this->studentA, 4)->assertStatus(201));
        $this->assertSame('pending_instructor', BorrowRequest::find($id)->status);
        $this->assertCounts(10, 0, 10, 10, 'student sends the request');

        // Approved: still on the shelf, but promised for that day.
        $this->send('POST', "/api/borrow-requests/{$id}/approve", [], $this->instructor)->assertStatus(200);
        $this->assertCounts(10, 0, 10, 6, 'instructor approves');
        $nextDay = Carbon::parse($this->day)->addDay()->toDateString();
        $this->assertSame(10, $this->free($nextDay), 'Other days stay free');

        // Nobody else can book more than what is left that day.
        $this->create($this->studentB, 7)->assertStatus(400);

        // Ready for pickup: still on the shelf.
        $this->send('POST', "/api/borrow-requests/{$id}/release", [], $this->custodian)->assertStatus(200);
        $this->assertCounts(10, 0, 10, 6, 'custodian marks it ready');

        // Picked up: leaves the shelf and shows as out.
        $this->send('POST', "/api/borrow-requests/{$id}/pickup", [], $this->custodian)->assertStatus(200);
        $this->assertCounts(6, 4, 10, 6, 'student picks it up');

        // Student says it is back: not on the shelf until checked.
        $this->send('POST', "/api/borrow-requests/{$id}/return", [], $this->studentA)->assertStatus(200);
        $this->assertSame('pending_return', BorrowRequest::find($id)->status);
        $this->assertCounts(6, 4, 10, 6, 'student returns it');

        // Checked, all good: back on the shelf and free again.
        $this->send('POST', "/api/borrow-requests/{$id}/inspect-items", [
            'items' => [['itemId' => $this->itemId, 'status' => 'good']],
        ], $this->custodian)->assertStatus(200);
        $this->assertSame('returned', BorrowRequest::find($id)->status);
        $this->assertCounts(10, 0, 10, 10, 'custodian checks it, all good');
    }

    public function test_declined_and_cancelled_requests_free_what_they_held(): void
    {
        // Declined while waiting: nothing was held, nothing changes.
        $a = $this->createdId($this->create($this->studentA, 4)->assertStatus(201));
        $this->send('POST', "/api/borrow-requests/{$a}/reject", ['reason' => 'Not needed for this class'], $this->instructor)->assertStatus(200);
        $this->assertCounts(10, 0, 10, 10, 'instructor declines');

        // Approved, then cancelled by the student: the hold is released.
        $b = $this->createdId($this->create($this->studentB, 5)->assertStatus(201));
        $this->send('POST', "/api/borrow-requests/{$b}/approve", [], $this->instructor)->assertStatus(200);
        $this->assertSame(5, $this->free(null, $this->studentA));
        $this->send('DELETE', "/api/borrow-requests/{$b}", [], $this->studentB)->assertStatus(200);
        $this->assertCounts(10, 0, 10, 10, 'student cancels an approved request');
    }

    // ── losses and replacements ──────────────────────────────────────────────

    public function test_missing_and_damaged_units_leave_the_count_and_replacements_bring_it_back(): void
    {
        $req = $this->borrowed(4);
        $this->assertCounts(6, 4, 10, 6, 'picked up');

        // 2 good, 1 damaged, 1 missing.
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", [
            'items' => [[
                'itemId' => $this->itemId, 'status' => 'missing',
                'damagedQuantity' => 1, 'missingQuantity' => 1, 'additionalReturned' => 0,
                'dueDate' => Carbon::now()->addDays(7)->toDateString(),
            ]],
        ], $this->custodian)->assertStatus(200);

        // Only the 2 good ones go back; the lost 2 are no longer counted.
        $this->assertCounts(8, 0, 8, 8, 'checked: 1 damaged, 1 missing');

        $cases = ReplacementObligation::where('borrow_request_id', $req->id)->orderBy('type')->get();
        $this->assertSame(['damaged', 'missing'], $cases->pluck('type')->all());
        $this->assertSame([3, 3], $cases->pluck('amount')->all(), '1:3 ratio: 3 owed for each lost piece');

        // The student owes: a new request is refused until settled.
        $this->create($this->studentA, 1)->assertStatus(403);

        [$damaged, $missing] = [$cases[0], $cases[1]];

        // One piece handed in: count goes up by one, the case stays open.
        $this->send('PATCH', "/api/replacement-obligations/{$damaged->id}", ['resolutionType' => 'replacement', 'amountPaid' => 1], $this->custodian)->assertStatus(200);
        $this->assertCounts(9, 0, 9, 9, '1 of 3 replacements received');
        $this->assertSame('pending', $damaged->fresh()->status);

        // The rest of both cases.
        $this->send('PATCH', "/api/replacement-obligations/{$damaged->id}", ['resolutionType' => 'replacement', 'amountPaid' => 2], $this->custodian)->assertStatus(200);
        $this->send('PATCH', "/api/replacement-obligations/{$missing->id}", ['resolutionType' => 'replacement', 'amountPaid' => 3], $this->custodian)->assertStatus(200);
        $this->assertCounts(14, 0, 14, 14, 'all 6 replacements received');
        $this->assertSame(['replaced', 'replaced'], [$damaged->fresh()->status, $missing->fresh()->status]);
        $this->assertSame('resolved', $req->fresh()->status);

        // Settled: the student can borrow again.
        $this->create($this->studentA, 1)->assertStatus(201);
    }

    public function test_a_request_marked_missing_keeps_its_units_out_of_the_count(): void
    {
        $req = $this->borrowed(3);
        $this->send('POST', "/api/borrow-requests/{$req->id}/missing", [], $this->custodian)->assertSuccessful();
        $this->assertSame(7, $this->inventory()['shelf'], 'Missing units do not come back on the shelf');
        $this->assertGreaterThan(0, ReplacementObligation::where('borrow_request_id', $req->id)->count(), 'A replacement case is opened');
    }

    // ── walk-ins ─────────────────────────────────────────────────────────────

    private function walkIn(int $qty, string $returnDate, ?User $student = null)
    {
        $res = $this->send('POST', '/api/walk-in-transactions', array_filter([
            'studentName' => $student ? trim("{$student->first_name} {$student->last_name}") : 'Walk-in Guest',
            'studentUserId' => $student?->id,
            'returnDate' => $returnDate,
            'items' => [['itemId' => $this->itemId, 'name' => 'Sheet Pan', 'quantity' => $qty]],
        ], fn ($v) => $v !== null), $this->custodian)->assertStatus(201);
        $data = $this->decrypt($res);
        return $data['reference'] ?? $data['id'];
    }

    public function test_a_walk_in_takes_units_at_once_and_returns_them(): void
    {
        // Lent over the counter until the booked day: out immediately.
        $ref = $this->walkIn(3, $this->day . 'T17:00:00+08:00');
        $this->assertCounts(7, 3, 10, 7, 'walk-in lent');
        $after = Carbon::parse($this->day)->addDay()->toDateString();
        $this->assertSame(10, $this->free($after), 'Free again after its return date');

        // Returned in good shape.
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", [
            'items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'good']],
        ], $this->custodian)->assertStatus(200);
        $this->assertCounts(10, 0, 10, 10, 'walk-in returned');
    }

    public function test_a_walk_in_returned_damaged_opens_a_case_and_replacements_bring_the_count_back(): void
    {
        $ref = $this->walkIn(3, $this->day . 'T17:00:00+08:00', $this->studentA);
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", [
            'items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'damaged', 'replacementQuantity' => 1, 'notes' => 'Bent corner']],
        ], $this->custodian)->assertStatus(200);
        $this->assertCounts(9, 0, 9, 9, 'walk-in back with 1 damaged');

        // A case like a request's: 1 broken, 3 owed (1:3), price kept.
        $case = ReplacementObligation::sole();
        $this->assertSame(['damaged', 1, 3, 3, 250.0, (string) $this->studentA->id, null],
            [$case->type, $case->quantity, $case->ratio, $case->amount, $case->unit_price, (string) $case->student_id, $case->borrow_request_id]);

        // Shown on the replacement cases list with the walk-in's reference.
        $list = $this->decrypt($this->getJson('/api/replacement-obligations', $this->auth($this->custodian)))['obligations'];
        $this->assertSame('walk_in', $list[0]['source']);
        $this->assertSame($ref, $list[0]['requestCode']);
        $this->assertNull($list[0]['borrowRequestId']);
        $this->assertSame(trim("{$this->studentA->first_name} {$this->studentA->last_name}"), $list[0]['studentName']);
        // The student sees it on their own list too.
        $mine = $this->decrypt($this->getJson('/api/replacement-obligations', $this->auth($this->studentA)))['obligations'];
        $this->assertCount(1, $mine);

        // A student who owes from a walk-in cannot send a request either.
        $this->create($this->studentA, 1)->assertStatus(403);

        // Pieces handed in raise the count; all 3 settle it.
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 1], $this->custodian)->assertStatus(200);
        $this->assertCounts(10, 0, 10, 10, '1 of 3 received');
        $this->assertSame('missing', DB::table('walk_in_transactions')->where('reference', $ref)->value('status'));
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 2], $this->custodian)->assertStatus(200);
        $this->assertCounts(12, 0, 12, 12, 'all 3 received');
        $this->assertSame('replaced', $case->fresh()->status);
        $this->assertSame('resolved', DB::table('walk_in_transactions')->where('reference', $ref)->value('status'));
        $movement = DB::table('stock_movements')->where('type', 'replacement_received')->orderByDesc('id')->first();
        $this->assertSame($ref, $movement->source_label);

        $this->create($this->studentA, 1)->assertStatus(201);
    }

    public function test_a_walk_in_guest_with_no_account_gets_a_case_by_name(): void
    {
        $ref = $this->walkIn(2, $this->day . 'T17:00:00+08:00');
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", [
            'items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'missing', 'replacementQuantity' => 2]],
        ], $this->custodian)->assertStatus(200);
        $this->assertCounts(8, 0, 8, 8, 'walk-in back with 2 missing');

        $case = ReplacementObligation::sole();
        $this->assertNull($case->student_id);
        $this->assertSame(['missing', 2, 6], [$case->type, $case->quantity, $case->amount]);

        $row = $this->decrypt($this->getJson("/api/replacement-obligations/{$case->id}", $this->auth($this->custodian)))['obligation'];
        $this->assertSame('Walk-in Guest', $row['studentName']);
        $this->assertNull($row['studentId']);

        // No account to ping.
        $this->send('POST', "/api/replacement-obligations/{$case->id}/ping", ['message' => 'Please bring the pans'], $this->custodian)->assertStatus(409);

        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 6], $this->custodian)->assertStatus(200);
        $this->assertCounts(14, 0, 14, 14, 'all 6 received');
        $this->assertSame('resolved', DB::table('walk_in_transactions')->where('reference', $ref)->value('status'));
    }

    public function test_walk_in_cases_follow_who_may_see_the_walk_in(): void
    {
        $other = $this->user('instructor');
        $ref = $this->walkIn(1, $this->day . 'T17:00:00+08:00');
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", [
            'items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'damaged', 'replacementQuantity' => 1]],
        ], $this->custodian)->assertStatus(200);
        $case = ReplacementObligation::sole();

        // An instructor who did not lend it and whose class it is not for sees nothing.
        $this->assertSame([], $this->decrypt($this->getJson('/api/replacement-obligations', $this->auth($other)))['obligations']);
        $this->getJson("/api/replacement-obligations/{$case->id}", $this->auth($other))->assertStatus(403);
        // A request case still finishes as Resolved alongside walk-in cases.
        $req = $this->borrowed(1);
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", [
            'items' => [['itemId' => $this->itemId, 'status' => 'damaged', 'damagedQuantity' => 1, 'missingQuantity' => 0]],
        ], $this->custodian)->assertStatus(200);
        $reqCase = ReplacementObligation::where('borrow_request_id', $req->id)->sole();
        $this->send('PATCH', "/api/replacement-obligations/{$reqCase->id}", ['resolutionType' => 'replacement', 'amountPaid' => 3], $this->custodian)->assertStatus(200);
        $this->assertSame('resolved', $req->fresh()->status);
    }
}

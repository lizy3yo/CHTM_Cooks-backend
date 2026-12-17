<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\InventoryItem;
use App\Models\ReplacementObligation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Stock stays right and traceable: every change goes through the stock
 * ledger, request steps run once and in order, walk-ins move stock on the
 * server, and only the right roles can change inventory, users or reports.
 */
class StockLedgerTest extends TestCase
{
    use RefreshDatabase;

    private int $classCodeId;
    private int $itemId;
    private User $student;
    private User $instructor;
    private User $custodian;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }

        $this->student = $this->user('student');
        $this->instructor = $this->user('instructor');
        $this->custodian = $this->user('custodian');

        $this->classCodeId = $this->classCode('CK-101', $this->instructor);
        DB::table('class_code_student')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $this->student->id]);

        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
    }

    private function classCode(string $code, User $instructor): int
    {
        $id = DB::table('class_codes')->insertGetId([
            'code' => $code, 'course_code' => $code, 'course_name' => 'Kitchen Basics',
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $id, 'user_id' => $instructor->id]);
        return $id;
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
        return $this->json($method, $uri, $this->encrypt($body), $this->auth($as));
    }

    private function request(string $status, array $lines = [4], array $attrs = []): BorrowRequest
    {
        $req = BorrowRequest::create(array_merge([
            'student_id' => $this->student->id,
            'instructor_id' => $this->instructor->id,
            'class_code_id' => $this->classCodeId,
            'purpose' => 'Practical exam',
            'borrow_date' => Carbon::tomorrow(),
            'return_date' => Carbon::now()->addDays(3),
            'status' => $status,
            'created_by' => $this->student->id,
        ], $attrs));
        foreach ($lines as $qty) {
            DB::table('borrow_request_items')->insert([
                'borrow_request_id' => $req->id, 'item_id' => $this->itemId,
                'name' => 'Chef Knife', 'quantity' => $qty, 'category' => 'Knives',
            ]);
        }
        return $req;
    }

    private function stock(): int
    {
        $item = InventoryItem::find($this->itemId);
        return (int) $item->quantity + (int) $item->donations;
    }

    private function movements(?string $type = null)
    {
        return DB::table('stock_movements')->where('item_id', $this->itemId)
            ->when($type, fn ($q) => $q->where('type', $type))->orderBy('id')->get();
    }

    // ── request steps ────────────────────────────────────────────────────────

    public function test_pickup_takes_stock_once_and_records_it(): void
    {
        $req = $this->request('ready_for_pickup');

        $this->send('POST', "/api/borrow-requests/{$req->id}/pickup", [], $this->custodian)->assertStatus(200);
        $this->assertSame(6, $this->stock());

        // A double click or replayed action is refused and takes nothing more.
        $again = $this->send('POST', "/api/borrow-requests/{$req->id}/pickup", [], $this->custodian)->assertStatus(409);
        $this->assertSame('WRONG_STAGE', $this->decrypt($again)['code'] ?? null);
        $this->assertSame(6, $this->stock());

        $m = $this->movements('pickup');
        $this->assertCount(1, $m);
        $this->assertSame(-4, (int) $m[0]->change);
        $this->assertSame(10, (int) $m[0]->quantity_before);
        $this->assertSame(6, (int) $m[0]->quantity_after);
        $this->assertSame((string) $req->id, $m[0]->source_id);
    }

    public function test_steps_cannot_run_out_of_order(): void
    {
        $borrowed = $this->request('borrowed');
        $approved = $this->request('approved_instructor');

        // Cancelling after pickup would lose the units.
        $this->send('DELETE', "/api/borrow-requests/{$borrowed->id}", [], $this->student)->assertStatus(409);
        // Returning before pickup would restock units that never left.
        $this->send('POST', "/api/borrow-requests/{$approved->id}/return", [], $this->student)->assertStatus(409);
        // Approving or releasing again after pickup would undo it.
        $this->send('POST', "/api/borrow-requests/{$borrowed->id}/approve", [], $this->instructor)->assertStatus(409);
        $this->send('POST', "/api/borrow-requests/{$borrowed->id}/release", [], $this->custodian)->assertStatus(409);
        // Missing only applies to items that left the lab.
        $this->send('POST', "/api/borrow-requests/{$approved->id}/missing", [], $this->custodian)->assertStatus(409);
        $this->assertSame(0, ReplacementObligation::count());

        $this->assertSame('borrowed', $borrowed->fresh()->status);
        $this->assertSame('approved_instructor', $approved->fresh()->status);
    }

    public function test_inspection_must_cover_every_line_and_counts_repeated_items(): void
    {
        DB::table('inventory_items')->where('id', $this->itemId)->update(['quantity' => 4]);
        $req = $this->request('pending_return', [3, 3]);

        $one = ['itemId' => $this->itemId, 'status' => 'good'];
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", ['items' => [$one]], $this->custodian)
            ->assertStatus(422);
        $this->assertSame('pending_return', $req->fresh()->status);
        $this->assertSame(4, $this->stock());

        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", ['items' => [$one, $one]], $this->custodian)
            ->assertStatus(200);
        $this->assertSame('returned', $req->fresh()->status);
        $this->assertSame(10, $this->stock());
        $this->assertCount(2, $this->movements('return'));

        // A second inspection is refused.
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", ['items' => [$one, $one]], $this->custodian)
            ->assertStatus(409);
        $this->assertSame(10, $this->stock());
    }

    // ── walk-ins ─────────────────────────────────────────────────────────────

    private function walkIn(int $qty, User $as, ?string $returnDate = null)
    {
        return $this->send('POST', '/api/walk-in-transactions', [
            'studentName' => 'Walk-in Guest',
            'returnDate' => $returnDate ?? Carbon::now()->addDay()->toIso8601String(),
            'items' => [['itemId' => $this->itemId, 'name' => 'Chef Knife', 'quantity' => $qty]],
        ], $as);
    }

    public function test_walk_in_moves_stock_by_the_amount_on_the_server(): void
    {
        $created = $this->decrypt($this->walkIn(2, $this->custodian)->assertStatus(201));
        // Before the fix, lending 2 set the stock to 2.
        $this->assertSame(8, $this->stock());
        $this->assertCount(1, $this->movements('walk_in_out'));

        $ref = $created['id'] ?? $created['reference'];
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", [
            'items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'good']],
        ], $this->custodian)->assertStatus(200);
        $this->assertSame(10, $this->stock());

        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", [
            'items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'good']],
        ], $this->custodian)->assertStatus(409);
        $this->assertSame(10, $this->stock());
    }

    public function test_walk_in_cannot_take_units_promised_to_an_approved_request(): void
    {
        $this->request('approved_instructor', [9], ['borrow_date' => Carbon::today()]);

        $this->walkIn(2, $this->custodian)->assertStatus(409);
        $this->assertSame(10, $this->stock());
        $this->walkIn(1, $this->custodian)->assertStatus(201);
        $this->assertSame(9, $this->stock());
    }

    // ── manual adjustments ───────────────────────────────────────────────────

    public function test_adjustment_needs_a_reason_and_is_recorded(): void
    {
        $url = "/api/inventory/items/{$this->itemId}/adjust";
        $this->send('POST', $url, ['change' => -2], $this->custodian)->assertStatus(400);
        $this->send('POST', $url, ['change' => -20, 'reason' => 'Broken during class'], $this->custodian)->assertStatus(422);
        $this->send('POST', $url, ['change' => -2, 'reason' => 'Broken during class'], $this->custodian)->assertStatus(200);
        $this->assertSame(8, $this->stock());

        $m = $this->movements('adjustment');
        $this->assertCount(1, $m);
        $this->assertSame('Broken during class', $m[0]->reason);
        // The monthly variance report still sees it as a deliberate adjustment.
        $this->assertTrue(DB::table('inventory_history')->where('entity_id', $this->itemId)
            ->where('metadata', 'like', '%Broken during class%')->exists());

        $card = $this->decrypt($this->getJson("/api/inventory/items/{$this->itemId}/movements", $this->auth($this->instructor))->assertStatus(200));
        $this->assertSame(-2, $card['movements'][0]['change']);
    }

    // ── permissions ──────────────────────────────────────────────────────────

    public function test_only_custodian_admin_and_superadmin_change_inventory(): void
    {
        $item = ['name' => 'Whisk', 'category' => 'Tools', 'quantity' => 3];
        foreach (['student', 'instructor'] as $role) {
            $as = $this->user($role);
            $this->send('POST', '/api/inventory/items', $item, $as)->assertStatus(403);
            $this->send('PATCH', "/api/inventory/items/{$this->itemId}", ['quantity' => 99], $as)->assertStatus(403);
            $this->send('DELETE', "/api/inventory/items/{$this->itemId}", [], $as)->assertStatus(403);
            $this->send('POST', "/api/inventory/items/{$this->itemId}/adjust", ['change' => 5, 'reason' => 'test'], $as)->assertStatus(403);
            $this->send('POST', '/api/inventory/categories', ['name' => 'X'], $as)->assertStatus(403);
        }
        $this->assertSame(10, $this->stock());

        // Students use the catalog, not the staff inventory or borrower lists.
        $this->getJson('/api/inventory/items', $this->auth($this->student))->assertStatus(403);
        $this->getJson('/api/inventory/borrowers', $this->auth($this->student))->assertStatus(403);
        $this->getJson('/api/inventory/items', $this->auth($this->instructor))->assertStatus(200);

        $this->send('POST', '/api/inventory/items', $item, $this->custodian)->assertStatus(201);
        $this->send('POST', '/api/inventory/items', $item + ['name' => 'Ladle'], $this->user('superadmin'))->assertStatus(201);
        $this->send('POST', '/api/inventory/items', $item + ['name' => 'Tongs'], $this->user('admin'))->assertStatus(201);
    }

    public function test_only_superadmin_manages_accounts(): void
    {
        $payload = ['email' => 'new@example.test', 'password' => 'Secret123!', 'firstName' => 'New', 'lastName' => 'User', 'role' => 'superadmin'];
        $this->send('POST', '/api/users', $payload, $this->student)->assertStatus(403);
        $this->json('PATCH', "/api/users?userId={$this->student->id}", $this->encrypt(['role' => 'superadmin']), $this->auth($this->student))->assertStatus(403);
        $this->json('DELETE', "/api/users?userId={$this->instructor->id}", $this->encrypt([]), $this->auth($this->custodian))->assertStatus(403);
        $this->assertSame('student', $this->student->fresh()->role);
        $this->getJson('/api/users', $this->auth($this->student))->assertStatus(403);
    }

    public function test_only_custodian_records_a_received_replacement_and_only_once(): void
    {
        $req = $this->request('missing');
        $ob = ReplacementObligation::create([
            'borrow_request_id' => $req->id, 'student_id' => $this->student->id, 'item_id' => $this->itemId,
            'item_name' => 'Chef Knife', 'quantity' => 1, 'type' => 'missing', 'status' => 'pending',
            'amount' => 1, 'amount_paid' => 0, 'resolution_type' => 'replacement',
            'incident_date' => now(), 'due_date' => now()->addDays(7), 'created_by' => $this->custodian->id,
        ]);
        $body = ['resolutionType' => 'replacement', 'amountPaid' => 1];

        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", $body, $this->student)->assertStatus(403);
        $this->assertSame(10, $this->stock());

        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", $body, $this->custodian)->assertStatus(200);
        $this->assertSame(11, $this->stock());
        $this->assertCount(1, $this->movements('replacement_received'));

        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", $body, $this->custodian)->assertStatus(409);
        $this->assertSame(11, $this->stock());
    }

    // ── reports ──────────────────────────────────────────────────────────────

    public function test_instructor_reports_cover_only_their_classes(): void
    {
        $other = $this->user('instructor');
        $otherClass = $this->classCode('CK-202', $other);
        $this->request('pending_instructor', [1], ['created_at' => now()]);
        $this->request('pending_instructor', [1], ['instructor_id' => $other->id, 'class_code_id' => $otherClass, 'created_at' => now()]);
        $this->request('pending_instructor', [1], ['instructor_id' => $other->id, 'class_code_id' => $otherClass, 'created_at' => now()]);

        $total = fn (User $as, string $q = '') => $this->decrypt(
            $this->getJson("/api/reports/analytics?period=month{$q}", $this->auth($as))->assertStatus(200)
        )['borrowRequests']['borrowingAverages']['totalRequests'];

        $this->assertSame(1, $total($this->instructor));
        // Asking for another instructor's class returns nothing.
        $this->assertSame(0, $total($this->instructor, "&class_code_id={$otherClass}"));
        $this->assertSame(2, $total($other));
        $this->assertSame(3, $total($this->custodian));
    }

    // ── Part 2: condition, counts, alerts, availability, recycle bin ───────────

    public function test_catalog_availability_filter_is_applied(): void
    {
        DB::table('inventory_items')->insertGetId([
            'name' => 'Zester', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 0, 'under_repair' => 2, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $names = fn (string $filter) => collect($this->decrypt(
            $this->getJson("/api/inventory/catalog?availability={$filter}", $this->auth($this->student))->assertStatus(200)
        )['items'])->pluck('name')->all();

        $this->assertSame(['Chef Knife', 'Zester'], $names('all'));
        $this->assertSame(['Chef Knife'], $names('available'));
        $this->assertSame(['Zester'], $names('outofstock'));
        $this->assertSame(['Zester'], $names('maintenance'));
    }

    public function test_repair_and_write_off_keep_owned_units_straight(): void
    {
        $url = "/api/inventory/items/{$this->itemId}/condition";
        $this->send('POST', $url, ['action' => 'to_repair', 'units' => 11, 'reason' => 'Cracked'], $this->custodian)->assertStatus(422);
        $this->send('POST', $url, ['action' => 'to_repair', 'units' => 3, 'reason' => 'Cracked handles'], $this->custodian)->assertStatus(200);
        $item = InventoryItem::find($this->itemId);
        $this->assertSame(7, $this->stock());
        $this->assertSame(3, (int) $item->under_repair);

        $this->send('POST', $url, ['action' => 'from_repair', 'units' => 1, 'reason' => 'Fixed'], $this->custodian)->assertStatus(200);
        $this->send('POST', $url, ['action' => 'dispose_repair', 'units' => 2, 'reason' => 'Beyond repair'], $this->custodian)->assertStatus(200);
        $item->refresh();
        $this->assertSame(8, $this->stock());
        $this->assertSame(0, (int) $item->under_repair);
        $this->assertSame(2, (int) $item->disposed);
        $this->assertSame(['repair_out', 'repair_return', 'disposal'], $this->movements()->pluck('type')->all());

        // Instructors look, they do not change condition.
        $this->send('POST', $url, ['action' => 'to_repair', 'units' => 1, 'reason' => 'x x x'], $this->instructor)->assertStatus(403);
    }

    public function test_physical_count_changes_nothing_until_approved(): void
    {
        $this->request('ready_for_pickup');
        // A difference needs a reason.
        $this->send('POST', '/api/inventory/counts', ['lines' => [['itemId' => $this->itemId, 'counted' => 8]]], $this->custodian)->assertStatus(422);
        $count = $this->decrypt($this->send('POST', '/api/inventory/counts', [
            'lines' => [['itemId' => $this->itemId, 'counted' => 8, 'reason' => 'Two missing from cabinet B']],
        ], $this->custodian)->assertStatus(201));
        $this->assertSame('submitted', $count['status']);
        $this->assertSame(10, $this->stock());

        // A request is picked up between the count and the approval: the
        // approval applies the difference (−2), it does not reset to 8.
        $req = BorrowRequest::where('status', 'ready_for_pickup')->first();
        $this->send('POST', "/api/borrow-requests/{$req->id}/pickup", [], $this->custodian)->assertStatus(200);
        $this->assertSame(6, $this->stock());

        // Instructors cannot approve; admin can.
        $this->send('POST', "/api/inventory/counts/{$count['id']}/approve", [], $this->instructor)->assertStatus(403);
        $done = $this->decrypt($this->send('POST', "/api/inventory/counts/{$count['id']}/approve", [], $this->user('admin'))->assertStatus(200));
        $this->assertSame('approved', $done['status']);
        $this->assertSame(-2, $done['lines'][0]['applied']);
        $this->assertSame(4, $this->stock());
        $this->assertCount(1, $this->movements('count_correction'));

        $this->send('POST', "/api/inventory/counts/{$count['id']}/approve", [], $this->custodian)->assertStatus(409);
        $this->assertSame(4, $this->stock());
        // Admin can submit counts too.
        $this->send('POST', '/api/inventory/counts', ['lines' => [['itemId' => $this->itemId, 'counted' => 4]]], $this->user('admin'))->assertStatus(201);
    }

    public function test_low_stock_notifies_custodians_once(): void
    {
        DB::table('inventory_items')->where('id', $this->itemId)->update(['reorder_level' => 7]);
        $adjust = fn ($change) => $this->send('POST', "/api/inventory/items/{$this->itemId}/adjust", ['change' => $change, 'reason' => 'Broken in class'], $this->custodian)->assertStatus(200);

        $adjust(-2); // 8 owned: fine
        $this->assertSame(0, \App\Models\Notification::where('type', 'inventory_low_stock')->count());
        $adjust(-1); // 7 owned: low → one alert per custodian/superadmin
        $this->assertSame(1, \App\Models\Notification::where('type', 'inventory_low_stock')->count());
        $adjust(-1); // still low: no repeat
        $this->assertSame(1, \App\Models\Notification::where('type', 'inventory_low_stock')->count());

        $item = $this->decrypt($this->getJson("/api/inventory/items/{$this->itemId}", $this->auth($this->custodian)));
        $this->assertSame('low', $item['stockStatus'] ?? $item['item']['stockStatus'] ?? null);
    }

    public function test_walk_ins_count_against_later_requests(): void
    {
        $this->walkIn(8, $this->custodian, Carbon::now()->addDays(3)->toIso8601String())->assertStatus(201);
        $free = \App\Services\AvailabilityService::forDates(InventoryItem::whereKey($this->itemId)->get(), [Carbon::tomorrow()->toDateString(), Carbon::now()->addDays(5)->toDateString()]);
        // Tomorrow the walk-in still holds 8 of the 10.
        $this->assertSame(2, $free[$this->itemId][Carbon::tomorrow()->toDateString()]['free']);
        // After its return date all 10 are free again.
        $this->assertSame(10, $free[$this->itemId][Carbon::now()->addDays(5)->toDateString()]['free']);

        // Listed among the borrowers.
        $borrowers = $this->decrypt($this->getJson('/api/inventory/borrowers', $this->auth($this->custodian)))['borrowers'];
        $this->assertSame('walk_in', $borrowers[0]['source']);
    }

    public function test_recycle_bin_purges_after_30_days_and_category_restore_brings_items_back(): void
    {
        $catId = DB::table('inventory_categories')->insertGetId(['name' => 'Knives', 'item_count' => 1, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inventory_items')->where('id', $this->itemId)->update(['category_id' => $catId]);

        $this->send('DELETE', "/api/inventory/categories/{$catId}", ['reason' => 'Reorganising'], $this->custodian)->assertStatus(200);
        $this->assertNull(InventoryItem::find($this->itemId));

        $doc = \App\Models\DeletedInventoryCategory::first();
        $res = $this->decrypt($this->send('POST', '/api/inventory/deleted', ['deletedId' => $doc->id, 'type' => 'category'], $this->custodian)->assertStatus(200));
        $this->assertSame(1, $res['restoredItems']);
        $restored = InventoryItem::find($this->itemId);
        $this->assertNotNull($restored);
        $this->assertSame('Knives', $restored->category);

        // Delete the item, then let 31 days pass.
        $this->send('DELETE', "/api/inventory/items/{$this->itemId}", ['reason' => 'Old'], $this->custodian)->assertStatus(200);
        \App\Services\InventoryPurge::run(Carbon::now()->addDays(29));
        $this->assertNotNull(InventoryItem::withTrashed()->find($this->itemId));
        \App\Services\InventoryPurge::run(Carbon::now()->addDays(31));
        $this->assertNull(InventoryItem::withTrashed()->find($this->itemId));
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * System test of every inventory action through the real API:
 * who may do it (custodian, admin, superadmin), who is refused (student,
 * instructor), validation, and that each change shows up in what the app
 * reads back (item, stock card, catalog, recycle bin, archive).
 */
class SystemInventoryTest extends TestCase
{
    use RefreshDatabase;

    private User $student;
    private User $student2;
    private User $instructor;
    private User $custodian;
    private User $admin;
    private User $superadmin;
    private int $knivesId;
    private int $pastryId;
    private int $itemId;
    private int $classCodeId;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        // Never reach Cloudinary or any other host from these tests.
        config(['services.cloudinary.cloud_name' => null, 'services.cloudinary.api_key' => null, 'services.cloudinary.api_secret' => null]);
        Http::preventStrayRequests();
        Storage::fake('public');

        $this->student = $this->user('student', ['first_name' => 'Zelda', 'last_name' => 'Quixote']);
        $this->student2 = $this->user('student');
        $this->instructor = $this->user('instructor');
        $this->custodian = $this->user('custodian');
        $this->admin = $this->user('admin');
        $this->superadmin = $this->user('superadmin');

        $this->knivesId = DB::table('inventory_categories')->insertGetId(['name' => 'Knives', 'item_count' => 1, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->pastryId = DB::table('inventory_categories')->insertGetId(['name' => 'Pastry', 'item_count' => 0, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'category_id' => $this->knivesId, 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'eom_count' => 10, 'unit_price' => 500, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->classCodeId = DB::table('class_codes')->insertGetId([
            'code' => 'CK-101', 'course_code' => 'CK-101', 'course_name' => 'Kitchen Basics',
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $this->instructor->id]);
        DB::table('class_code_student')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $this->student->id]);
        DB::table('class_code_student')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $this->student2->id]);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function user(string $role, array $attrs = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true] + $attrs);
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

    /** POST, decrypted, asserting the status. */
    private function ok(string $method, string $uri, array $body, User $as, int $status = 200): array
    {
        $res = $this->send($method, $uri, $body, $as);
        $this->assertSame($status, $res->status(), "{$method} {$uri} as {$as->role}: " . json_encode($this->decrypt($res)));
        return $this->decrypt($res);
    }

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

    private function read(string $uri, ?User $as = null, int $status = 200): array
    {
        $res = $this->getJson($uri, $this->auth($as ?? $this->custodian));
        $this->assertSame($status, $res->status(), "GET {$uri}: " . json_encode($this->decrypt($res)));
        return $this->decrypt($res);
    }

    private function item(?int $id = null, ?User $as = null): array
    {
        return $this->read('/api/inventory/items/' . ($id ?? $this->itemId), $as);
    }

    /** Stock card, newest first. */
    private function card(?int $id = null): array
    {
        return $this->read('/api/inventory/items/' . ($id ?? $this->itemId) . '/movements')['movements'];
    }

    /** Items the student catalog lists, keyed by name. */
    private function catalog(string $query = '', ?User $as = null): array
    {
        return $this->read('/api/inventory/catalog' . ($query !== '' ? '?' . $query : ''), $as ?? $this->student);
    }

    private function catalogNames(string $query = ''): array
    {
        return array_column($this->catalog($query)['items'], 'name');
    }

    private function newItem(string $name, int $qty = 5, array $attrs = []): int
    {
        return DB::table('inventory_items')->insertGetId($attrs + [
            'name' => $name, 'category' => 'Knives', 'category_id' => $this->knivesId, 'tools_or_equipment' => 'Tools',
            'quantity' => $qty, 'eom_count' => $qty, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A borrow request in a given status holding $qty of the Chef Knife (stock already taken if borrowed). */
    private function borrowRequest(string $status, int $qty, ?int $itemId = null): BorrowRequest
    {
        $req = BorrowRequest::create([
            'student_id' => $this->student->id,
            'instructor_id' => $this->instructor->id,
            'class_code_id' => $this->classCodeId,
            'purpose' => 'Practical exam',
            'borrow_date' => Carbon::now()->subDay(),
            'return_date' => Carbon::now()->addDays(3),
            'status' => $status,
            'created_by' => $this->student->id,
        ]);
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $itemId ?? $this->itemId,
            'name' => 'Chef Knife', 'quantity' => $qty, 'category' => 'Knives',
        ]);
        if (in_array($status, ['borrowed', 'pending_return'], true)) {
            DB::table('inventory_items')->where('id', $itemId ?? $this->itemId)->decrement('quantity', $qty);
        }
        return $req;
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('pan.png', base64_decode(self::PNG));
    }

    private function upload(User $as, $file)
    {
        $this->freshControllers();
        return $this->withHeaders($this->auth($as))->post('/api/inventory/upload', ['file' => $file]);
    }

    private function deletedDocFor(int $itemId): ?string
    {
        $bin = $this->read('/api/inventory/deleted?limit=100')['items'];
        foreach ($bin as $doc) {
            if ($doc['type'] === 'item' && (int) $doc['originalId'] === $itemId) {
                return $doc['id'];
            }
        }
        return null;
    }

    private function donationBody(array $extra = []): array
    {
        return $extra + [
            'inventoryAction' => 'add_to_existing', 'inventoryItemId' => $this->itemId, 'donorName' => 'Alumni Batch 2010',
            'quantity' => 3, 'purpose' => 'Lab support', 'date' => Carbon::now()->toDateString(),
        ];
    }

    // ── 1. role matrix ───────────────────────────────────────────────────────

    /** Every inventory write a student or instructor might try, with a valid body. */
    private function writeAttempts(): array
    {
        $id = $this->itemId;
        $countId = DB::table('stock_counts')->insertGetId(['reference' => 'CNT-T', 'status' => 'submitted', 'counted_by' => $this->custodian->id, 'counted_by_name' => 'C', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_count_lines')->insert(['stock_count_id' => $countId, 'item_id' => $id, 'item_name' => 'Chef Knife', 'expected' => 10, 'counted' => 4, 'reason' => 'Missing']);
        $donationId = DB::table('donations')->insertGetId(['receipt_number' => 'DON-T-1', 'donor_name' => 'D', 'item_name' => 'Chef Knife', 'quantity' => 1, 'purpose' => 'x', 'date' => now(), 'inventory_action' => 'add_to_existing', 'inventory_item_id' => $id, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now()]);
        $binId = DB::table('deleted_inventory_items')->insertGetId(['original_id' => 999999, 'item_data' => json_encode(['name' => 'Ghost', 'category' => 'Knives', 'quantity' => 1, 'created_by' => $this->custodian->id]), 'deleted_by' => $this->custodian->id, 'deleted_by_name' => 'C', 'deleted_by_role' => 'custodian', 'deleted_at' => now(), 'scheduled_deletion' => now()->addDays(30), 'reason' => 'x']);

        return [
            ['POST', '/api/inventory/categories', ['name' => 'Hacked']],
            ['PATCH', "/api/inventory/categories/{$this->knivesId}", ['name' => 'Hacked']],
            ['DELETE', "/api/inventory/categories/{$this->knivesId}", ['reason' => 'x']],
            ['POST', '/api/inventory/items', ['name' => 'Hacked', 'category' => 'Knives', 'quantity' => 1]],
            ['POST', '/api/inventory/items/bulk', ['items' => [['name' => 'Hacked', 'category' => 'Knives', 'quantity' => 1]]]],
            ['DELETE', '/api/inventory/items/bulk-delete', ['ids' => [$id]]],
            ['DELETE', "/api/inventory/items/{$id}", ['reason' => 'x']],
            ['POST', "/api/inventory/items/{$id}/adjust", ['change' => -5, 'reason' => 'Broken in class']],
            ['POST', "/api/inventory/items/{$id}/reconcile-stock", ['countedQuantity' => 1]],
            ['POST', "/api/inventory/items/{$id}/condition", ['action' => 'dispose_shelf', 'units' => 2, 'reason' => 'Cracked']],
            ['POST', '/api/inventory/counts', ['lines' => [['itemId' => $id, 'counted' => 1, 'reason' => 'x']]]],
            ['POST', "/api/inventory/counts/{$countId}/approve", []],
            ['POST', "/api/inventory/counts/{$countId}/reject", ['note' => 'Redo']],
            ['PATCH', '/api/inventory/required', ['itemIds' => [$id], 'isrequired' => true]],
            ['POST', '/api/inventory/archived', ['itemId' => $id]],
            ['POST', '/api/inventory/deleted', ['deletedId' => $binId, 'type' => 'item']],
            ['DELETE', '/api/inventory/deleted', ['deletedId' => $binId, 'type' => 'item']],
            ['POST', '/api/donations', $this->donationBody()],
            ['PATCH', "/api/donations/{$donationId}", ['quantityToAdd' => 5]],
            ['PUT', "/api/donations/{$donationId}", ['quantity' => 9]],
            ['DELETE', "/api/donations/{$donationId}", []],
            ['POST', '/api/donations/deeds', ['representativeName' => 'R', 'program' => 'BSHM', 'dateDonated' => Carbon::now()->toDateString(), 'items' => [['itemName' => 'Chef Knife', 'quantity' => 4]]]],
            ['POST', "/api/donations/{$donationId}/deed", ['fileUrl' => 'https://example.com/deed.pdf']],
            ['POST', '/api/donations/import', ['rows' => [['donorName' => 'D', 'itemName' => 'Chef Knife', 'quantity' => 2]]]],
        ];
    }

    private function snapshot(): array
    {
        return [
            'items' => DB::table('inventory_items')->whereNull('deleted_at')->orderBy('id')->get(['id', 'name', 'quantity', 'donations', 'is_required', 'archived', 'disposed', 'category_id'])->toArray(),
            'categories' => DB::table('inventory_categories')->orderBy('id')->get(['id', 'name'])->toArray(),
            'movements' => DB::table('stock_movements')->count(),
            'counts' => DB::table('stock_counts')->get(['id', 'status'])->toArray(),
            'donations' => DB::table('donations')->get(['id', 'quantity'])->toArray(),
            'deeds' => DB::table('donation_deeds')->count(),
            'bin' => DB::table('deleted_inventory_items')->count(),
        ];
    }

    public function test_students_are_refused_every_inventory_and_donation_write(): void
    {
        $attempts = $this->writeAttempts();
        $before = $this->snapshot();
        foreach ($attempts as [$method, $uri, $body]) {
            $this->assertSame(403, $this->send($method, $uri, $body, $this->student)->status(), "student {$method} {$uri}");
        }
        $this->assertSame(403, $this->send('PATCH', "/api/inventory/items/{$this->itemId}", ['name' => 'Hacked'], $this->student)->status());
        $this->assertSame(403, $this->upload($this->student, $this->png())->status());
        $this->assertEquals($before, $this->snapshot(), 'Nothing changed after the refused student writes');
    }

    public function test_instructors_are_refused_every_inventory_and_donation_write_except_detail_edits(): void
    {
        $attempts = $this->writeAttempts();
        $before = $this->snapshot();
        foreach ($attempts as [$method, $uri, $body]) {
            $this->assertSame(403, $this->send($method, $uri, $body, $this->instructor)->status(), "instructor {$method} {$uri}");
        }
        $this->assertSame(403, $this->upload($this->instructor, $this->png())->status());
        $this->assertEquals($before, $this->snapshot(), 'Nothing changed after the refused instructor writes');
    }

    public function test_student_reads_are_limited_to_catalog_and_categories(): void
    {
        $count = $this->ok('POST', '/api/inventory/counts', ['lines' => [['itemId' => $this->itemId, 'counted' => 10]]], $this->custodian, 201);
        foreach ([
            '/api/inventory/items', "/api/inventory/items/{$this->itemId}", "/api/inventory/items/{$this->itemId}/movements",
            '/api/inventory/movements', '/api/inventory/archived', '/api/inventory/deleted', '/api/inventory/activity-logs',
            '/api/inventory/export', '/api/inventory/borrowers', '/api/inventory/counts', "/api/inventory/counts/{$count['id']}",
            '/api/donations',
        ] as $uri) {
            $this->assertSame(403, $this->getJson($uri, $this->auth($this->student))->status(), "student GET {$uri}");
        }
        $this->read('/api/inventory/catalog', $this->student);
        $this->read('/api/inventory/categories', $this->student);
    }

    public function test_students_read_required_items_through_the_catalog(): void
    {
        DB::table('inventory_items')->where('id', $this->itemId)->update(['is_required' => true]);
        // The staff list stays staff-only; students see required items in the catalog.
        $this->assertSame(403, $this->getJson('/api/inventory/required', $this->auth($this->student))->status());
        $this->assertContains('Chef Knife', $this->catalogNames('required=required'));
    }

    public function test_instructors_can_read_every_staff_inventory_view(): void
    {
        $count = $this->ok('POST', '/api/inventory/counts', ['lines' => [['itemId' => $this->itemId, 'counted' => 10]]], $this->custodian, 201);
        foreach ([
            '/api/inventory/items', "/api/inventory/items/{$this->itemId}", "/api/inventory/items/{$this->itemId}/movements",
            '/api/inventory/movements', '/api/inventory/required', '/api/inventory/archived', '/api/inventory/deleted',
            '/api/inventory/activity-logs', '/api/inventory/borrowers', '/api/inventory/counts', "/api/inventory/counts/{$count['id']}",
            '/api/donations', '/api/inventory/catalog', '/api/inventory/categories',
        ] as $uri) {
            $this->assertSame(200, $this->getJson($uri, $this->auth($this->instructor))->status(), "instructor GET {$uri}");
        }
        $this->assertSame(200, $this->getJson('/api/inventory/export', $this->auth($this->instructor))->baseResponse->getStatusCode());
    }

    public function test_catalog_never_shows_who_borrowed_only_counts(): void
    {
        $this->borrowRequest('borrowed', 4);
        $day = Carbon::today('Asia/Manila')->addDays(2)->toDateString();
        $res = $this->getJson("/api/inventory/catalog?dates={$day}", $this->auth($this->student2));
        $res->assertStatus(200);
        $payload = $this->decrypt($res);
        $raw = json_encode($payload);
        $this->assertStringNotContainsString('Zelda', $raw);
        $this->assertStringNotContainsString('Quixote', $raw);
        $this->assertStringNotContainsString($this->student->email, $raw);
        $knife = collect($payload['items'])->firstWhere('id', (string) $this->itemId);
        $this->assertSame(4, $knife['released']);
        $this->assertSame(6, $knife['available']);
        $this->assertArrayHasKey($day, $knife['availability']);
        // Staff do see the borrower.
        $borrowers = $this->read('/api/inventory/borrowers')['borrowers'];
        $this->assertSame('Zelda Quixote', $borrowers[0]['student']['name']);
    }

    // ── 2. one full successful write cycle per managing role ───────────────

    private function fullWriteCycle(User $as): void
    {
        $tag = ucfirst($as->role);

        // Category create / edit.
        $cat = $this->ok('POST', '/api/inventory/categories', ['name' => "Cat {$tag}", 'description' => 'd'], $as, 201);
        $this->ok('PATCH', "/api/inventory/categories/{$cat['id']}", ['description' => 'edited'], $as);
        $this->assertContains("Cat {$tag}", array_column($this->read('/api/inventory/categories', $this->student)['categories'], 'name'));

        // Item create.
        $item = $this->ok('POST', '/api/inventory/items', ['name' => "Pan {$tag}", 'category' => "Cat {$tag}", 'categoryId' => (int) $cat['id'], 'quantity' => 6, 'donations' => 2, 'unitPrice' => 300, 'maxQuantityPerRequest' => 3], $as, 201);
        $id = (int) $item['id'];
        $this->assertSame([6, 2, 8, 8], [$item['quantity'], $item['donations'], $item['available'], $item['currentCount']]);
        $this->assertSame('item_created', $this->card($id)[0]['type']);

        // Edit (details + count with reason).
        $edited = $this->ok('PATCH', "/api/inventory/items/{$id}", ['name' => "Big Pan {$tag}", 'quantity' => 7, 'adjustmentReason' => 'Recount'], $as);
        $this->assertSame("Big Pan {$tag}", $edited['name']);
        $this->assertSame(9, $edited['available']);

        // Adjust with a reason.
        $adjusted = $this->ok('POST', "/api/inventory/items/{$id}/adjust", ['change' => -2, 'reason' => 'Dropped and bent'], $as);
        $this->assertSame(7, $adjusted['available']);

        // Write off.
        $disposed = $this->ok('POST', "/api/inventory/items/{$id}/condition", ['action' => 'dispose_shelf', 'units' => 1, 'reason' => 'Cracked base'], $as);
        $this->assertSame([6, 1], [$disposed['available'], $disposed['disposed']]);

        // Reconcile a recorded shortfall.
        DB::table('inventory_items')->where('id', $id)->update(['stock_discrepancy' => 1]);
        $rec = $this->ok('POST', "/api/inventory/items/{$id}/reconcile-stock", ['countedQuantity' => 3, 'notes' => 'Shelf count'], $as);
        $this->assertSame(0, $rec['stockDiscrepancy']);

        // Required flag.
        $this->ok('PATCH', '/api/inventory/required', ['itemIds' => [$id], 'isrequired' => true], $as);
        $this->assertTrue($this->item($id)['isrequired']);

        // Physical count submit + approve, another submit + reject.
        $before = $this->item($id)['available'];
        $count = $this->ok('POST', '/api/inventory/counts', ['lines' => [['itemId' => $id, 'counted' => $before + 1, 'reason' => 'Found one']]], $as, 201);
        $this->ok('POST', "/api/inventory/counts/{$count['id']}/approve", [], $as);
        $this->assertSame($before + 1, $this->item($id)['available']);
        $count2 = $this->ok('POST', '/api/inventory/counts', ['lines' => [['itemId' => $id, 'counted' => 0, 'reason' => 'All gone?']]], $as, 201);
        $this->ok('POST', "/api/inventory/counts/{$count2['id']}/reject", ['note' => 'Wrong shelf'], $as);
        $this->assertSame($before + 1, $this->item($id)['available']);

        // Donations: create, add, update, delete, deed, attach deed, import.
        $don = $this->ok('POST', '/api/donations', $this->donationBody(['inventoryItemId' => $id, 'quantity' => 2]), $as, 201);
        $this->ok('PATCH', "/api/donations/{$don['id']}", ['quantityToAdd' => 1], $as);
        $this->ok('PUT', "/api/donations/{$don['id']}", ['quantity' => 4], $as);
        $this->ok('POST', "/api/donations/{$don['id']}/deed", ['fileUrl' => 'https://example.com/deed.pdf'], $as);
        $this->ok('DELETE', "/api/donations/{$don['id']}", [], $as);
        $this->ok('POST', '/api/donations/deeds', ['representativeName' => "Rep {$tag}", 'program' => 'BSHM', 'dateDonated' => Carbon::now()->toDateString(), 'items' => [['itemName' => "Big Pan {$tag}", 'quantity' => 1]]], $as, 201);
        $this->ok('POST', '/api/donations/import', ['rows' => [['donorName' => 'D', 'itemName' => "Big Pan {$tag}", 'quantity' => 1]]], $as);

        // Archive and restore.
        $this->ok('PATCH', "/api/inventory/items/{$id}", ['archived' => true], $as);
        $this->assertNotContains("Big Pan {$tag}", $this->catalogNames());
        $this->ok('POST', '/api/inventory/archived', ['itemId' => $id], $as);
        $this->assertContains("Big Pan {$tag}", $this->catalogNames());

        // Delete, restore, delete, purge.
        $this->ok('DELETE', "/api/inventory/items/{$id}", ['reason' => 'Old'], $as);
        $doc = $this->deletedDocFor($id);
        $this->assertNotNull($doc);
        $this->ok('POST', '/api/inventory/deleted', ['deletedId' => $doc, 'type' => 'item'], $as);
        $this->item($id);
        $this->ok('DELETE', "/api/inventory/items/{$id}", ['reason' => 'Old'], $as);
        $this->ok('DELETE', '/api/inventory/deleted', ['deletedId' => $this->deletedDocFor($id), 'type' => 'item'], $as);
        $this->assertNull(DB::table('inventory_items')->find($id));

        // Bulk add + bulk delete.
        $bulk = $this->ok('POST', '/api/inventory/items/bulk', ['items' => [['name' => "Bulk A {$tag}", 'category' => 'Knives', 'quantity' => 2], ['name' => "Bulk B {$tag}", 'category' => 'Knives', 'quantity' => 3]]], $as);
        $this->assertSame(2, $bulk['createdCount']);
        $bulkIds = DB::table('inventory_items')->whereIn('name', ["Bulk A {$tag}", "Bulk B {$tag}"])->pluck('id')->all();
        $this->ok('DELETE', '/api/inventory/items/bulk-delete', ['ids' => $bulkIds], $as);

        // Category delete.
        $this->ok('DELETE', "/api/inventory/categories/{$cat['id']}", ['reason' => 'Unused'], $as);

        // Image upload.
        $up = $this->upload($as, $this->png());
        $this->assertSame(200, $up->status(), json_encode($this->decrypt($up)));
        $this->assertNotEmpty($this->decrypt($up)['url']);
    }

    public function test_custodian_can_run_every_inventory_write(): void
    {
        $this->fullWriteCycle($this->custodian);
    }

    public function test_admin_can_run_every_inventory_write(): void
    {
        $this->fullWriteCycle($this->admin);
    }

    public function test_superadmin_can_run_every_inventory_write(): void
    {
        $this->fullWriteCycle($this->superadmin);
    }

    // ── 3. create / bulk / categories ───────────────────────────────────────

    public function test_create_item_records_opening_movement_and_shows_everywhere(): void
    {
        $item = $this->ok('POST', '/api/inventory/items', ['name' => 'Whisk', 'category' => 'Pastry', 'categoryId' => $this->pastryId, 'quantity' => 4, 'donations' => 1], $this->custodian, 201);
        $card = $this->card((int) $item['id']);
        $this->assertCount(1, $card);
        $this->assertSame(['item_created', 5, 0, 5], [$card[0]['type'], $card[0]['change'], $card[0]['before'], $card[0]['after']]);
        $this->assertNotEmpty($card[0]['userName']);
        $this->assertSame(1, (int) DB::table('inventory_categories')->where('id', $this->pastryId)->value('item_count'));
        $this->assertContains('Whisk', $this->catalogNames());
        $logs = $this->read('/api/inventory/activity-logs?entityType=item&entityId=' . $item['id'])['activityLogs'];
        $this->assertSame('item_created', $logs[0]['action']);
        $this->assertSame('custodian', $logs[0]['userRole']);
    }

    public function test_create_item_validation_returns_4xx(): void
    {
        $base = ['name' => 'Ladle', 'category' => 'Knives', 'quantity' => 2];
        foreach ([
            ['quantity' => -1], ['donations' => -2], ['maxQuantityPerRequest' => 0], ['unitPrice' => -5],
            ['picture' => 'http://evil.example/x.png'], ['name' => ''], ['quantity' => 'many'],
        ] as $bad) {
            $this->assertSame(400, $this->send('POST', '/api/inventory/items', $bad + $base, $this->admin)->status(), json_encode($bad));
        }
        $this->assertSame(400, $this->send('POST', '/api/inventory/items', ['name' => 'Ladle', 'quantity' => 2], $this->admin)->status(), 'missing category');
        $this->assertSame(0, DB::table('inventory_items')->where('name', 'Ladle')->count());
    }

    public function test_create_item_with_unknown_category_id_is_a_4xx_not_500(): void
    {
        // BUG: createItem validates categoryId only as 'nullable|integer' (InventoryController.php:770),
        // so an id that does not exist hits the inventory_items.category_id foreign key and the
        // request fails with a 500 instead of a validation error.
        $res = $this->send('POST', '/api/inventory/items', ['name' => 'Ladle', 'category' => 'Ghost', 'categoryId' => 987654, 'quantity' => 2], $this->custodian);
        $this->assertNotSame(500, $res->status(), 'Unknown categoryId must be a validation error: ' . substr(json_encode($this->decrypt($res)), 0, 300));
        $this->assertGreaterThanOrEqual(400, $res->status());
    }

    public function test_bulk_create_imports_with_movements_and_rejects_a_bad_sheet_whole(): void
    {
        $res = $this->ok('POST', '/api/inventory/items/bulk', ['items' => [
            ['name' => 'Tongs', 'category' => 'Knives', 'categoryId' => $this->knivesId, 'quantity' => 3],
            ['name' => 'Spatula', 'category' => 'Pastry', 'categoryId' => $this->pastryId, 'quantity' => 0],
        ]], $this->superadmin);
        $this->assertSame([2, 0], [$res['createdCount'], $res['failedCount']]);
        $tongs = DB::table('inventory_items')->where('name', 'Tongs')->value('id');
        $this->assertSame('import', $this->card((int) $tongs)[0]['type']);
        $this->assertSame(2, (int) DB::table('inventory_categories')->where('id', $this->knivesId)->value('item_count'));

        $this->assertSame(400, $this->send('POST', '/api/inventory/items/bulk', ['items' => [
            ['name' => 'Good', 'category' => 'Knives', 'quantity' => 3],
            ['name' => 'Bad', 'category' => 'Knives', 'quantity' => -3],
        ]], $this->superadmin)->status());
        $this->assertSame(0, DB::table('inventory_items')->whereIn('name', ['Good', 'Bad'])->count());
        $this->assertSame(400, $this->send('POST', '/api/inventory/items/bulk', [], $this->superadmin)->status());
    }

    public function test_category_create_edit_and_validation(): void
    {
        $cat = $this->ok('POST', '/api/inventory/categories', ['name' => 'Cookware'], $this->custodian, 201);
        $this->assertSame(400, $this->send('POST', '/api/inventory/categories', [], $this->custodian)->status());
        $this->assertSame(400, $this->send('POST', '/api/inventory/categories', ['name' => str_repeat('x', 300)], $this->custodian)->status());
        $this->assertSame(400, $this->send('PATCH', "/api/inventory/categories/{$cat['id']}", ['name' => ''], $this->custodian)->status());
        $this->assertSame(404, $this->send('PATCH', '/api/inventory/categories/999999', ['name' => 'X'], $this->custodian)->status());
        $this->assertSame(404, $this->send('DELETE', '/api/inventory/categories/999999', [], $this->custodian)->status());

        // The code does not forbid duplicate names (no unique rule or index); documented, not asserted as a bug.
        $dup = $this->send('POST', '/api/inventory/categories', ['name' => 'Cookware'], $this->custodian);
        $this->assertLessThan(500, $dup->status());
    }

    public function test_renaming_a_category_renames_it_on_its_items(): void
    {
        $this->ok('PATCH', "/api/inventory/categories/{$this->knivesId}", ['name' => 'Blades'], $this->admin);
        $this->assertContains('Blades', array_column($this->read('/api/inventory/categories', $this->student)['categories'], 'name'));
        // BUG: updateCategory (InventoryController.php:437-439) only saves the category row. Items keep
        // the old name in inventory_items.category, so the item still says "Knives", and filtering the
        // catalog (category=Blades) or staff list (category=Blades) finds nothing.
        $this->assertSame('Blades', $this->item()['category'], 'Item should carry the renamed category');
        $this->assertContains('Chef Knife', $this->catalogNames('category=Blades'));
    }

    public function test_deleting_a_category_with_items_sends_both_to_the_recycle_bin_and_restore_brings_them_back(): void
    {
        $this->ok('DELETE', "/api/inventory/categories/{$this->knivesId}", ['reason' => 'Reorganising'], $this->custodian);
        $this->read("/api/inventory/items/{$this->itemId}", null, 404);
        $this->assertNotContains('Chef Knife', $this->catalogNames());
        $this->assertNotContains('Knives', array_column($this->read('/api/inventory/categories', $this->student)['categories'], 'name'));

        $bin = $this->read('/api/inventory/deleted')['items'];
        $this->assertEqualsCanonicalizing(['item', 'category'], array_column($bin, 'type'));
        $catDoc = collect($bin)->firstWhere('type', 'category');
        $res = $this->ok('POST', '/api/inventory/deleted', ['deletedId' => $catDoc['id'], 'type' => 'category'], $this->custodian);
        $this->assertSame(1, $res['restoredItems']);
        $item = $this->item();
        $this->assertSame('Knives', $item['category']);
        $this->assertSame(10, $item['available']);
        $this->assertContains('Chef Knife', $this->catalogNames('category=Knives'));
        $this->assertSame(0, $this->read('/api/inventory/deleted')['total']);
    }

    public function test_restoring_an_item_whose_category_was_deleted_keeps_it_linked(): void
    {
        $this->ok('DELETE', "/api/inventory/categories/{$this->knivesId}", ['reason' => 'Reorganising'], $this->custodian);
        $bin = collect($this->read('/api/inventory/deleted')['items']);
        // Restoring the item on its own brings its category back from the bin with it.
        $this->ok('POST', '/api/inventory/deleted', ['deletedId' => $bin->firstWhere('type', 'item')['id'], 'type' => 'item'], $this->custodian);
        $this->assertSame(10, $this->item()['available']);
        $cat = collect($this->read('/api/inventory/categories')['categories'])->firstWhere('name', 'Knives');
        $this->assertNotNull($cat);
        $this->assertSame($cat['id'], $this->item()['categoryId'], 'Item should be linked to the restored category');
        $this->assertSame(1, $cat['itemCount']);
        $this->assertContains('Chef Knife', $this->catalogNames('category=Knives'));
        $this->assertSame(0, $this->read('/api/inventory/deleted')['total'], 'The category left the bin too');
    }

    // ── 4. edit (PATCH) ─────────────────────────────────────────────────────

    public function test_instructor_detail_edit_is_allowed_and_visible(): void
    {
        $res = $this->ok('PATCH', "/api/inventory/items/{$this->itemId}", ['name' => 'Santoku', 'categoryId' => $this->pastryId, 'specification' => '18 cm', 'description' => 'Hollow edge'], $this->instructor);
        $this->assertSame(['Santoku', 'Pastry', '18 cm', 'Hollow edge'], [$res['name'], $res['category'], $res['specification'], $res['description']]);
        $this->assertContains('Santoku', $this->catalogNames('category=Pastry'));
        $this->assertSame(1, (int) DB::table('inventory_categories')->where('id', $this->pastryId)->value('item_count'));
        $this->assertSame(0, (int) DB::table('inventory_categories')->where('id', $this->knivesId)->value('item_count'));
        $this->assertSame([], $this->card(), 'A details edit moves no stock');
    }

    public function test_instructor_edit_of_any_forbidden_field_is_refused_whole(): void
    {
        foreach ([
            ['quantity' => 3], ['donations' => 4], ['eomCount' => 1], ['unitPrice' => 1], ['maxQuantityPerRequest' => 1],
            ['isrequired' => true], ['archived' => true], ['reorderLevel' => 2], ['toolsOrEquipment' => 'Equipment'],
            ['picture' => 'https://example.com/p.png'], ['adjustmentReason' => 'x'], ['name' => 'Sneaky', 'quantity' => 0],
        ] as $body) {
            $this->assertSame(403, $this->send('PATCH', "/api/inventory/items/{$this->itemId}", $body, $this->instructor)->status(), json_encode($body));
        }
        $item = $this->item();
        $this->assertSame(['Chef Knife', 10, 0, false, false], [$item['name'], $item['quantity'], $item['donations'], $item['isrequired'], $item['archived']]);
        $this->assertSame([], $this->card());
    }

    public function test_edit_validation_returns_4xx_and_unknown_item_404(): void
    {
        foreach ([['quantity' => -1], ['name' => ''], ['maxQuantityPerRequest' => 0], ['unitPrice' => -1], ['adjustmentType' => 'multiply'], ['isrequired' => 'perhaps']] as $bad) {
            $this->assertSame(400, $this->send('PATCH', "/api/inventory/items/{$this->itemId}", $bad, $this->custodian)->status(), json_encode($bad));
        }
        $this->assertSame(404, $this->send('PATCH', '/api/inventory/items/999999', ['name' => 'X'], $this->custodian)->status());
        $this->assertSame(10, $this->item()['quantity']);
    }

    public function test_edit_with_unknown_category_id_is_a_4xx_not_500(): void
    {
        // BUG: updateItem validates categoryId only as 'nullable|integer' (InventoryController.php:838);
        // a non-existent id violates the category_id foreign key and returns 500.
        $res = $this->send('PATCH', "/api/inventory/items/{$this->itemId}", ['categoryId' => 987654], $this->custodian);
        $this->assertNotSame(500, $res->status(), 'Unknown categoryId must be a validation error: ' . substr(json_encode($this->decrypt($res)), 0, 300));
    }

    public function test_count_edit_goes_through_the_ledger_with_and_without_reason(): void
    {
        $this->ok('PATCH', "/api/inventory/items/{$this->itemId}", ['quantity' => 8, 'adjustmentReason' => 'Two cracked'], $this->admin);
        $this->ok('PATCH', "/api/inventory/items/{$this->itemId}", ['donations' => 2], $this->admin);
        $card = $this->card();
        $this->assertSame(['edit', 2, 8, 10], [$card[0]['type'], $card[0]['change'], $card[0]['before'], $card[0]['after']]);
        $this->assertSame(['adjustment', -2, 10, 8, 'Two cracked'], [$card[1]['type'], $card[1]['change'], $card[1]['before'], $card[1]['after'], $card[1]['reason']]);
        $item = $this->item();
        $this->assertSame([8, 2, 10, 10], [$item['quantity'], $item['donations'], $item['available'], $item['currentCount']]);
    }

    public function test_editing_an_item_that_is_currently_borrowed_keeps_loans_straight(): void
    {
        $this->borrowRequest('borrowed', 4);
        $before = $this->item();
        $this->assertSame([6, 4, 10], [$before['available'], $before['released'], $before['currentCount']]);

        $this->ok('PATCH', "/api/inventory/items/{$this->itemId}", ['name' => 'Chef Knife 20cm', 'quantity' => 5, 'adjustmentReason' => 'One lost'], $this->custodian);
        $after = $this->item();
        $this->assertSame(['Chef Knife 20cm', 5, 4, 9], [$after['name'], $after['available'], $after['released'], $after['currentCount']]);
        $borrowers = $this->read('/api/inventory/borrowers')['borrowers'];
        $this->assertSame(4, $borrowers[0]['quantity']);
    }

    // ── 5. adjust / condition / reconcile ───────────────────────────────────

    public function test_adjust_needs_a_reason_and_cannot_go_below_zero(): void
    {
        $url = "/api/inventory/items/{$this->itemId}/adjust";
        foreach ([['change' => -2], ['change' => -2, 'reason' => ''], ['change' => -2, 'reason' => 'ab'], ['change' => 0, 'reason' => 'Nothing'], ['change' => 'lots', 'reason' => 'Recount'], ['change' => 1.5, 'reason' => 'Recount'], ['change' => 2, 'reason' => 'Recount', 'type' => 'repair_out']] as $bad) {
            $this->assertSame(400, $this->send('POST', $url, $bad, $this->custodian)->status(), json_encode($bad));
        }
        $this->assertSame(422, $this->send('POST', $url, ['change' => -11, 'reason' => 'Too many'], $this->custodian)->status());
        $this->assertSame(404, $this->send('POST', '/api/inventory/items/999999/adjust', ['change' => 1, 'reason' => 'Recount'], $this->custodian)->status());
        $this->assertSame(10, $this->item()['available']);
        $this->assertSame([], $this->card());

        $res = $this->ok('POST', $url, ['change' => -10, 'reason' => 'All sent out'], $this->custodian);
        $this->assertSame([0, 'out'], [$res['available'], $res['stockStatus']]);
    }

    public function test_adjust_takes_own_units_first_then_donations_and_records_before_after(): void
    {
        DB::table('inventory_items')->where('id', $this->itemId)->update(['quantity' => 2, 'donations' => 3]);
        $res = $this->ok('POST', "/api/inventory/items/{$this->itemId}/adjust", ['change' => -4, 'reason' => 'Broken in class'], $this->superadmin);
        $this->assertSame([0, 1, 1], [$res['quantity'], $res['donations'], $res['available']]);
        $m = $this->card()[0];
        $this->assertSame(['adjustment', -4, 5, 1, 2, 0, 3, 1, 'Broken in class'], [$m['type'], $m['change'], $m['before'], $m['after'], $m['quantityBefore'], $m['quantityAfter'], $m['donationsBefore'], $m['donationsAfter'], $m['reason']]);
        $this->assertSame(trim($this->superadmin->first_name . ' ' . $this->superadmin->last_name), $m['userName']);
        $all = $this->read("/api/inventory/movements?itemId={$this->itemId}")['movements'];
        $this->assertSame($m['id'], $all[0]['id']);
    }

    public function test_condition_write_off_validates_and_moves_stock(): void
    {
        $url = "/api/inventory/items/{$this->itemId}/condition";
        foreach ([['action' => 'dispose_shelf', 'units' => 0, 'reason' => 'Cracked'], ['action' => 'dispose_shelf', 'units' => 1], ['action' => 'melt', 'units' => 1, 'reason' => 'Cracked'], ['action' => 'dispose_shelf', 'units' => -3, 'reason' => 'Cracked']] as $bad) {
            $this->assertSame(400, $this->send('POST', $url, $bad, $this->admin)->status(), json_encode($bad));
        }
        $this->assertSame(422, $this->send('POST', $url, ['action' => 'dispose_shelf', 'units' => 11, 'reason' => 'Cracked'], $this->admin)->status());
        $this->assertSame(404, $this->send('POST', '/api/inventory/items/999999/condition', ['action' => 'dispose_shelf', 'units' => 1, 'reason' => 'Cracked'], $this->admin)->status());

        $res = $this->ok('POST', $url, ['action' => 'dispose_shelf', 'units' => 3, 'reason' => 'Handles snapped'], $this->admin);
        $this->assertSame([7, 3, 7], [$res['available'], $res['disposed'], $res['currentCount']]);
        $m = $this->card()[0];
        $this->assertSame(['disposal', -3, 10, 7], [$m['type'], $m['change'], $m['before'], $m['after']]);
    }

    public function test_reconcile_clears_a_shortfall_once_and_validates(): void
    {
        $url = "/api/inventory/items/{$this->itemId}/reconcile-stock";
        $this->assertSame(400, $this->send('POST', $url, [], $this->custodian)->status(), 'Nothing to fix and no count given');
        DB::table('inventory_items')->where('id', $this->itemId)->update(['stock_discrepancy' => 2]);
        $this->assertSame(400, $this->send('POST', $url, ['countedQuantity' => -1], $this->custodian)->status());
        $this->assertSame(404, $this->send('POST', '/api/inventory/items/999999/reconcile-stock', [], $this->custodian)->status());

        $res = $this->ok('POST', $url, ['countedQuantity' => 8, 'notes' => 'Counted twice'], $this->custodian);
        $this->assertSame([8, 0], [$res['available'], $res['stockDiscrepancy']]);
        $this->assertSame(['reconcile', -2], [$this->card()[0]['type'], $this->card()[0]['change']]);
        // Counting the same number again changes nothing and adds no line.
        $this->ok('POST', $url, ['countedQuantity' => 8], $this->custodian);
        $this->assertCount(1, $this->card());
    }

    public function test_import_keeps_donated_pieces_and_last_months_count(): void
    {
        $this->ok('POST', '/api/inventory/items/bulk', ['items' => [
            ['name' => 'Import both', 'category' => 'Knives', 'quantity' => 10, 'donations' => 2, 'eomCount' => 9],
            ['name' => 'Import plain', 'category' => 'Knives', 'quantity' => 4],
        ]], $this->admin);

        $this->assertDatabaseHas('inventory_items', ['name' => 'Import both', 'quantity' => 10, 'donations' => 2, 'eom_count' => 9]);
        $this->assertDatabaseHas('inventory_items', ['name' => 'Import plain', 'quantity' => 4, 'donations' => 0, 'eom_count' => 4]);
    }

    public function test_any_equipment_can_be_recounted_and_donated_pieces_are_part_of_the_count(): void
    {
        DB::table('inventory_items')->where('id', $this->itemId)->update(['quantity' => 12, 'donations' => 4, 'stock_discrepancy' => 0]);
        $url = "/api/inventory/items/{$this->itemId}/reconcile-stock";

        $res = $this->ok('POST', $url, ['countedQuantity' => 15], $this->custodian);
        $this->assertSame([15, 11, 4], [$res['available'], $res['quantity'], $res['donations']]);
        $this->assertSame(['reconcile', -1], [$this->card()[0]['type'], $this->card()[0]['change']]);

        $res = $this->ok('POST', $url, ['countedQuantity' => 2], $this->custodian);
        $this->assertSame([2, 0, 2], [$res['available'], $res['quantity'], $res['donations']]);
    }

    public function test_replayed_adjust_request_is_not_applied_twice(): void
    {
        // The exact same encrypted envelope sent twice (a replay, not a new click).
        $envelope = $this->encrypt(['change' => -1, 'reason' => 'Broken in class']);
        $this->freshControllers();
        $this->json('POST', "/api/inventory/items/{$this->itemId}/adjust", $envelope, $this->auth($this->custodian))->assertStatus(200);
        $this->freshControllers();
        $second = $this->json('POST', "/api/inventory/items/{$this->itemId}/adjust", $envelope, $this->auth($this->custodian));
        // BUG: DecryptRequestAndEncryptResponse.php:50-54 says "Replay attack prevention" but only checks the
        // timestamp is within 120 s; it never remembers the iv/nonce. The identical envelope is accepted again
        // and the stock drops twice (10 -> 8).
        $this->assertSame(9, $this->item()['available'], 'A replayed envelope must not apply twice (second status: ' . $second->status() . ')');
    }

    // ── 6. physical counts ──────────────────────────────────────────────────

    public function test_physical_count_changes_nothing_until_approved_then_applies_difference(): void
    {
        $count = $this->ok('POST', '/api/inventory/counts', ['lines' => [['itemId' => $this->itemId, 'counted' => 7, 'reason' => 'Three missing']], 'scopeLabel' => 'Cabinet A'], $this->custodian, 201);
        $this->assertSame(['submitted', 10, 7, -3], [$count['status'], $count['lines'][0]['expected'], $count['lines'][0]['counted'], $count['lines'][0]['difference']]);
        $this->assertSame(10, $this->item()['available']);
        $this->assertSame([], $this->card());
        $listed = collect($this->read('/api/inventory/counts', $this->instructor)['counts'])->firstWhere('id', $count['id']);
        $this->assertSame(-3, $listed['netDifference']);

        $done = $this->ok('POST', "/api/inventory/counts/{$count['id']}/approve", ['note' => 'OK'], $this->superadmin);
        $this->assertSame(['approved', -3], [$done['status'], $done['lines'][0]['applied']]);
        $this->assertSame(7, $this->item()['available']);
        $m = $this->card()[0];
        $this->assertSame(['count_correction', -3, 10, 7, $count['reference']], [$m['type'], $m['change'], $m['before'], $m['after'], $m['sourceLabel']]);

        // Second approve and a late reject are refused; nothing moves again.
        $this->assertSame(409, $this->send('POST', "/api/inventory/counts/{$count['id']}/approve", [], $this->custodian)->status());
        $this->assertSame(409, $this->send('POST', "/api/inventory/counts/{$count['id']}/reject", ['note' => 'Too late'], $this->custodian)->status());
        $this->assertSame(7, $this->item()['available']);
        $this->assertCount(1, $this->card());
    }

    public function test_rejected_count_changes_nothing_and_needs_a_note(): void
    {
        $count = $this->ok('POST', '/api/inventory/counts', ['lines' => [['itemId' => $this->itemId, 'counted' => 2, 'reason' => 'Eight missing']]], $this->admin, 201);
        $this->assertSame(400, $this->send('POST', "/api/inventory/counts/{$count['id']}/reject", [], $this->custodian)->status());
        $done = $this->ok('POST', "/api/inventory/counts/{$count['id']}/reject", ['note' => 'Counted the wrong cabinet'], $this->custodian);
        $this->assertSame('rejected', $done['status']);
        $this->assertSame(10, $this->item()['available']);
        $this->assertSame([], $this->card());
        $this->assertSame(409, $this->send('POST', "/api/inventory/counts/{$count['id']}/reject", ['note' => 'Again'], $this->custodian)->status());
        $this->assertSame(409, $this->send('POST', "/api/inventory/counts/{$count['id']}/approve", [], $this->custodian)->status());
        $this->assertSame(10, $this->item()['available']);
    }

    public function test_count_submit_validation(): void
    {
        $url = '/api/inventory/counts';
        $this->assertSame(400, $this->send('POST', $url, [], $this->custodian)->status());
        $this->assertSame(400, $this->send('POST', $url, ['lines' => []], $this->custodian)->status());
        $this->assertSame(400, $this->send('POST', $url, ['lines' => [['itemId' => $this->itemId, 'counted' => -1, 'reason' => 'x']]], $this->custodian)->status());
        $this->assertSame(422, $this->send('POST', $url, ['lines' => [['itemId' => $this->itemId, 'counted' => 9]]], $this->custodian)->status(), 'difference without reason');
        $this->assertSame(422, $this->send('POST', $url, ['lines' => [['itemId' => 999999, 'counted' => 9, 'reason' => 'x']]], $this->custodian)->status());
        $this->assertSame(404, $this->send('POST', '/api/inventory/counts/999999/approve', [], $this->custodian)->status());
        $this->assertSame(404, $this->send('POST', '/api/inventory/counts/999999/reject', ['note' => 'x'], $this->custodian)->status());
        $this->assertSame(0, DB::table('stock_counts')->count());
    }

    // ── 7. required / archive ───────────────────────────────────────────────

    public function test_required_flag_shows_in_catalog_and_required_list(): void
    {
        $other = $this->newItem('Paring Knife');
        $res = $this->ok('PATCH', '/api/inventory/required', ['itemIds' => [$this->itemId, $other, 999999], 'isrequired' => true], $this->custodian);
        $this->assertSame(2, $res['updatedCount']);
        $this->assertEqualsCanonicalizing(['Chef Knife', 'Paring Knife'], $this->catalogNames('required=required'));
        $this->assertCount(2, $this->read('/api/inventory/required', $this->instructor)['items']);
        $this->ok('PATCH', '/api/inventory/required', ['itemIds' => [$other], 'isrequired' => false], $this->admin);
        $this->assertSame(['Chef Knife'], $this->catalogNames('required=required'));
        $this->assertSame(400, $this->send('PATCH', '/api/inventory/required', ['isrequired' => true], $this->custodian)->status());
        $this->assertSame(400, $this->send('PATCH', '/api/inventory/required', ['itemIds' => ['abc'], 'isrequired' => true], $this->custodian)->status());
    }

    public function test_archived_items_leave_the_catalog_and_return_when_restored(): void
    {
        $this->ok('PATCH', "/api/inventory/items/{$this->itemId}", ['archived' => true], $this->custodian);
        $this->assertNotContains('Chef Knife', $this->catalogNames());
        $this->assertNotContains('Chef Knife', array_column($this->read('/api/inventory/items')['items'], 'name'));
        $this->assertSame(['Chef Knife'], array_column($this->read('/api/inventory/archived', $this->instructor)['items'], 'name'));

        $this->ok('POST', '/api/inventory/archived', ['itemId' => $this->itemId], $this->superadmin);
        $this->assertContains('Chef Knife', $this->catalogNames());
        $this->assertSame(0, $this->read('/api/inventory/archived')['total']);
        $this->assertSame(10, $this->item()['available']);
        // Restoring twice changes nothing more.
        $this->ok('POST', '/api/inventory/archived', ['itemId' => $this->itemId], $this->superadmin);
        $this->assertSame(10, $this->item()['available']);
        $this->assertSame(400, $this->send('POST', '/api/inventory/archived', [], $this->custodian)->status());
        $this->assertSame(404, $this->send('POST', '/api/inventory/archived', ['itemId' => 999999], $this->custodian)->status());
    }

    // ── 8. delete / restore / purge ─────────────────────────────────────────

    public function test_deleted_item_goes_to_recycle_bin_and_restores_with_its_stock(): void
    {
        $this->ok('DELETE', "/api/inventory/items/{$this->itemId}", ['reason' => 'Replaced'], $this->custodian);
        $this->read("/api/inventory/items/{$this->itemId}", null, 404);
        $this->assertNotContains('Chef Knife', $this->catalogNames());
        $this->assertSame(0, (int) DB::table('inventory_categories')->where('id', $this->knivesId)->value('item_count'));
        $this->assertSame(404, $this->send('DELETE', "/api/inventory/items/{$this->itemId}", [], $this->custodian)->status(), 'second delete');
        $this->assertSame(404, $this->send('POST', "/api/inventory/items/{$this->itemId}/adjust", ['change' => 1, 'reason' => 'Recount'], $this->custodian)->status(), 'deleted items cannot be adjusted');

        $doc = $this->deletedDocFor($this->itemId);
        $bin = collect($this->read('/api/inventory/deleted')['items'])->firstWhere('id', $doc);
        $this->assertSame('Replaced', $bin['reason']);
        $this->assertGreaterThanOrEqual(29, $bin['daysRemaining']);
        $this->assertLessThanOrEqual(30, $bin['daysRemaining']);

        $this->ok('POST', '/api/inventory/deleted', ['deletedId' => $doc, 'type' => 'item'], $this->admin);
        $item = $this->item();
        $this->assertSame([10, 10, 'Knives'], [$item['available'], $item['currentCount'], $item['category']]);
        $this->assertContains('Chef Knife', $this->catalogNames());
        $this->assertSame(1, (int) DB::table('inventory_categories')->where('id', $this->knivesId)->value('item_count'));
        // Restoring the same record twice is refused.
        $this->assertSame(404, $this->send('POST', '/api/inventory/deleted', ['deletedId' => $doc, 'type' => 'item'], $this->admin)->status());
        $this->assertSame(1, (int) DB::table('inventory_categories')->where('id', $this->knivesId)->value('item_count'));
    }

    public function test_delete_and_restore_keep_the_counts_and_are_logged(): void
    {
        // Deleting hides the item; it is not a count change, so the stock card
        // stays as it was and the activity log records who deleted and restored it.
        $this->ok('DELETE', "/api/inventory/items/{$this->itemId}", ['reason' => 'Replaced'], $this->custodian);
        $this->ok('POST', '/api/inventory/deleted', ['deletedId' => $this->deletedDocFor($this->itemId), 'type' => 'item'], $this->custodian);
        $this->assertSame(10, $this->item()['available']);
        $this->assertSame([], $this->card());
        $actions = DB::table('inventory_history')->where('entity_id', (string) $this->itemId)->pluck('action')->all();
        $this->assertContains('item_deleted', $actions);
        $this->assertContains('item_restored', $actions);
    }

    public function test_recycle_bin_validation(): void
    {
        foreach (['POST', 'DELETE'] as $method) {
            $this->assertSame(400, $this->send($method, '/api/inventory/deleted', ['deletedId' => 1], $this->custodian)->status());
            $this->assertSame(400, $this->send($method, '/api/inventory/deleted', ['deletedId' => 1, 'type' => 'shelf'], $this->custodian)->status());
            $this->assertSame(404, $this->send($method, '/api/inventory/deleted', ['deletedId' => 999999, 'type' => 'item'], $this->custodian)->status());
            $this->assertSame(404, $this->send($method, '/api/inventory/deleted', ['deletedId' => 999999, 'type' => 'category'], $this->custodian)->status());
        }
    }

    public function test_permanent_delete_removes_the_item_for_good(): void
    {
        $this->ok('DELETE', "/api/inventory/items/{$this->itemId}", ['reason' => 'Broken'], $this->custodian);
        $doc = $this->deletedDocFor($this->itemId);
        $this->ok('DELETE', '/api/inventory/deleted', ['deletedId' => $doc, 'type' => 'item'], $this->superadmin);
        $this->assertNull(DB::table('inventory_items')->find($this->itemId));
        $this->assertSame(0, $this->read('/api/inventory/deleted')['total']);
        $this->assertSame(404, $this->send('POST', '/api/inventory/deleted', ['deletedId' => $doc, 'type' => 'item'], $this->custodian)->status());
    }

    public function test_permanent_delete_keeps_borrowing_history_and_replacement_cases(): void
    {
        $returned = $this->borrowRequest('returned', 2);
        $active = $this->borrowRequest('borrowed', 3);
        // Equipment out on loan cannot be deleted at all.
        $this->ok('DELETE', "/api/inventory/items/{$this->itemId}", ['reason' => 'Old'], $this->custodian, 409);
        DB::table('borrow_requests')->where('id', $active->id)->update(['status' => 'returned']);

        // Once back it can; removing it for good keeps a hidden record because
        // past requests name it, so their lines survive.
        $this->ok('DELETE', "/api/inventory/items/{$this->itemId}", ['reason' => 'Old'], $this->custodian);
        $this->ok('DELETE', '/api/inventory/deleted', ['deletedId' => $this->deletedDocFor($this->itemId), 'type' => 'item'], $this->custodian);
        $this->assertSame(1, DB::table('borrow_request_items')->where('borrow_request_id', $returned->id)->count());
        $this->assertSame(1, DB::table('borrow_request_items')->where('borrow_request_id', $active->id)->count());
        $this->assertSame(0, $this->read('/api/inventory/deleted')['total']);
        $this->assertNotContains('Chef Knife', $this->catalogNames());
    }

    public function test_bulk_delete_with_valid_and_unknown_ids_deletes_only_the_real_ones(): void
    {
        $a = $this->newItem('Paring Knife');
        $res = $this->ok('DELETE', '/api/inventory/items/bulk-delete', ['ids' => [$this->itemId, $a, 999999], 'reason' => 'Clear out'], $this->admin);
        $this->assertStringContainsString('2', $res['message']);
        $this->assertSame([], $this->catalogNames());
        $this->assertSame(2, $this->read('/api/inventory/deleted')['total']);
        $this->assertSame(400, $this->send('DELETE', '/api/inventory/items/bulk-delete', ['ids' => ['abc']], $this->admin)->status());
        $this->assertSame(400, $this->send('DELETE', '/api/inventory/items/bulk-delete', [], $this->admin)->status());
        // Deleting already-deleted ids again does nothing.
        $res = $this->ok('DELETE', '/api/inventory/items/bulk-delete', ['ids' => [$this->itemId, $a]], $this->admin);
        $this->assertStringContainsString('0', $res['message']);
        $this->assertSame(2, $this->read('/api/inventory/deleted')['total']);
    }

    // ── 9. image upload ─────────────────────────────────────────────────────

    public function test_image_upload_accepts_images_and_rejects_other_files(): void
    {
        $this->assertSame(400, $this->upload($this->custodian, UploadedFile::fake()->createWithContent('notes.txt', 'hello'))->status());
        $this->assertSame(400, $this->upload($this->custodian, UploadedFile::fake()->createWithContent('evil.php', '<?php echo 1;'))->status());
        $this->freshControllers();
        $this->assertSame(400, $this->withHeaders($this->auth($this->custodian))->post('/api/inventory/upload', [])->status(), 'no file');
        $ok = $this->upload($this->custodian, $this->png());
        $this->assertSame(200, $ok->status());
        $this->assertTrue($this->decrypt($ok)['success']);
    }

    // ── 10. donations ───────────────────────────────────────────────────────

    public function test_donation_to_existing_item_adds_stock_through_the_ledger_and_not_eom(): void
    {
        $don = $this->ok('POST', '/api/donations', $this->donationBody(), $this->custodian, 201);
        $item = $this->item();
        $this->assertSame([10, 3, 13, 13], [$item['quantity'], $item['donations'], $item['available'], $item['currentCount']]);
        $this->assertSame(10, $item['eomCount'], 'Donations must not raise the starting count');
        $m = $this->card()[0];
        $this->assertSame(['donation', 3, 10, 13, $don['receiptNumber']], [$m['type'], $m['change'], $m['before'], $m['after'], $m['sourceLabel']]);

        $this->ok('PATCH', "/api/donations/{$don['id']}", ['quantityToAdd' => 2], $this->admin);
        $this->assertSame(15, $this->item()['available']);
        $this->assertSame(['donation', 2], [$this->card()[0]['type'], $this->card()[0]['change']]);

        $this->ok('PUT', "/api/donations/{$don['id']}", ['quantity' => 4], $this->superadmin);
        $this->assertSame(14, $this->item()['available']);
        $this->assertSame(['donation_edit', -1], [$this->card()[0]['type'], $this->card()[0]['change']]);

        $this->ok('DELETE', "/api/donations/{$don['id']}", [], $this->custodian);
        $this->assertSame([10, 0], [$this->item()['available'], $this->item()['donations']]);
        $this->assertSame(['donation_removed', -4], [$this->card()[0]['type'], $this->card()[0]['change']]);
        $this->assertSame(404, $this->send('DELETE', "/api/donations/{$don['id']}", [], $this->custodian)->status(), 'second delete');
        $this->assertSame(10, $this->item()['available']);
    }

    public function test_donation_as_new_item_creates_it_in_the_catalog(): void
    {
        $don = $this->ok('POST', '/api/donations', [
            'inventoryAction' => 'new_item', 'itemName' => 'Stand Mixer', 'category' => 'Pastry', 'categoryId' => $this->pastryId,
            'donorName' => 'Chef Ana', 'quantity' => 2, 'purpose' => 'Baking lab', 'date' => Carbon::now()->toDateString(),
        ], $this->custodian, 201);
        $item = $this->item((int) $don['inventoryItemId']);
        $this->assertSame([0, 2, 2], [$item['quantity'], $item['donations'], $item['available']]);
        $this->assertSame('donation', $this->card((int) $don['inventoryItemId'])[0]['type']);
        $this->assertContains('Stand Mixer', $this->catalogNames('category=Pastry'));
        $this->assertSame(1, (int) DB::table('inventory_categories')->where('id', $this->pastryId)->value('item_count'));
    }

    public function test_donation_validation_returns_4xx(): void
    {
        foreach ([
            ['quantity' => 0], ['quantity' => -2], ['inventoryAction' => 'gift'], ['inventoryItemId' => 999999], ['donorName' => ''], ['date' => 'someday'],
        ] as $bad) {
            $this->assertSame(400, $this->send('POST', '/api/donations', $bad + $this->donationBody(), $this->custodian)->status(), json_encode($bad));
        }
        $this->assertSame(400, $this->send('POST', '/api/donations', ['inventoryAction' => 'new_item', 'donorName' => 'D', 'quantity' => 1, 'purpose' => 'p', 'date' => '2026-12-01'], $this->custodian)->status(), 'new item without name');
        $this->assertSame(404, $this->send('PATCH', '/api/donations/999999', ['quantityToAdd' => 1], $this->custodian)->status());
        $this->assertSame(10, $this->item()['available']);
        $don = $this->ok('POST', '/api/donations', $this->donationBody(), $this->custodian, 201);
        $this->assertSame(400, $this->send('PATCH', "/api/donations/{$don['id']}", ['quantityToAdd' => 0], $this->custodian)->status());
        $this->assertSame(400, $this->send('PUT', "/api/donations/{$don['id']}", ['quantity' => 0], $this->custodian)->status());
        $this->assertSame(13, $this->item()['available']);
    }

    public function test_deed_with_items_adds_to_matching_items_and_creates_new_ones(): void
    {
        $res = $this->ok('POST', '/api/donations/deeds', [
            'representativeName' => 'Batch 2015', 'program' => 'BSHM', 'dateDonated' => Carbon::now()->toDateString(),
            'items' => [['itemName' => 'chef knife', 'quantity' => 2], ['itemName' => 'Piping Bag Set', 'quantity' => 5, 'toolsOrEquipment' => 'Tools']],
        ], $this->admin, 201);
        $this->assertCount(2, $res['donations']);
        $this->assertSame(12, $this->item()['available']);
        $this->assertSame('donation', $this->card()[0]['type']);
        $this->assertContains('Piping Bag Set', $this->catalogNames());

        $this->assertSame(400, $this->send('POST', '/api/donations/deeds', ['representativeName' => 'R', 'program' => 'BSHM', 'dateDonated' => Carbon::now()->toDateString()], $this->admin)->status(), 'no items and no OR');
        $this->assertSame(400, $this->send('POST', '/api/donations/deeds', ['representativeName' => 'R', 'program' => 'BSHM', 'dateDonated' => Carbon::now()->addDays(5)->toDateString(), 'items' => [['itemName' => 'X', 'quantity' => 1]]], $this->admin)->status(), 'future date');
        $this->assertSame(400, $this->send('POST', '/api/donations/deeds', ['representativeName' => 'R', 'program' => 'BSXX', 'dateDonated' => Carbon::now()->toDateString(), 'items' => [['itemName' => 'X', 'quantity' => 1]]], $this->admin)->status(), 'bad program');
        $this->assertSame(12, $this->item()['available']);
    }

    public function test_donation_import_is_all_or_nothing(): void
    {
        $bad = $this->send('POST', '/api/donations/import', ['rows' => [
            ['donorName' => 'A', 'itemName' => 'Chef Knife', 'quantity' => 2],
            ['donorName' => 'B', 'itemName' => 'Chef Knife', 'quantity' => 0],
        ]], $this->superadmin);
        $this->assertSame(422, $bad->status());
        $this->assertSame(10, $this->item()['available']);
        $this->assertSame(0, DB::table('donations')->count());
        $this->assertSame(400, $this->send('POST', '/api/donations/import', ['rows' => []], $this->superadmin)->status());

        $res = $this->ok('POST', '/api/donations/import', ['rows' => [
            ['donorName' => 'A', 'itemName' => 'Chef Knife', 'quantity' => 2],
            ['donorName' => 'B', 'itemName' => 'Rolling Pin', 'quantity' => 4, 'category' => 'Pastry'],
        ]], $this->superadmin);
        $this->assertSame([2, 1], [$res['imported'], $res['newItems']]);
        $this->assertSame(12, $this->item()['available']);
        $this->assertContains('Rolling Pin', $this->catalogNames('category=Pastry'));
    }

    public function test_students_cannot_read_donations_and_instructors_can(): void
    {
        $don = $this->ok('POST', '/api/donations', $this->donationBody(), $this->custodian, 201);
        $this->assertSame(403, $this->getJson('/api/donations', $this->auth($this->student))->status());
        $this->assertSame(403, $this->getJson("/api/donations/{$don['id']}", $this->auth($this->student))->status());
        $this->assertSame(1, $this->read('/api/donations', $this->instructor)['total']);
    }

    // ── 11. catalog params / export / staff reads ───────────────────────────

    public function test_catalog_search_filter_sort_and_paging(): void
    {
        $this->newItem('Paring Knife', 0, ['is_required' => true]);
        $this->newItem('Whisk', 5, ['category' => 'Pastry', 'category_id' => $this->pastryId, 'description' => 'Balloon type', 'created_at' => now()->addMinute()]);
        $this->newItem('Old Pan', 5, ['archived' => true]);

        $this->assertSame(['Chef Knife', 'Paring Knife', 'Whisk'], $this->catalogNames('sortBy=name'));
        $this->assertSame(['Whisk'], $this->catalogNames('search=WHISK'));
        $this->assertSame(['Whisk'], $this->catalogNames('search=balloon'));
        $this->assertSame(['Whisk'], $this->catalogNames('category=Pastry'));
        $this->assertSame(['Chef Knife', 'Whisk'], $this->catalogNames('availability=available'));
        $this->assertSame(['Paring Knife'], $this->catalogNames('availability=outofstock'));
        $this->assertSame(['Paring Knife'], $this->catalogNames('required=required'));
        $this->assertSame(['Chef Knife', 'Paring Knife', 'Whisk'], $this->catalogNames('sortBy=category'));
        $this->assertSame('Whisk', $this->catalogNames('sortBy=recent')[0]);
        $this->assertSame([], $this->catalogNames('search=zzz'));

        $page = $this->catalog('limit=1&page=2');
        $this->assertSame([3, 3, ['Paring Knife']], [$page['total'], $page['pages'], array_column($page['items'], 'name')]);
        $this->assertSame(200, $this->catalog('limit=100000')['limit']);
        $this->assertSame([], $this->catalog('dates=not-a-date')['dates']);
        $this->assertSame(3, $this->catalog()['summary']['totalItems'], 'archived items are not counted');

        $this->borrowRequest('borrowed', 1);
        $this->assertSame(['Chef Knife'], $this->catalogNames('availability=borrowed'));
    }

    public function test_export_returns_a_csv_file_with_safe_cells(): void
    {
        $this->newItem('=HYPERLINK("http://evil")', 1);
        $this->newItem('Archived Thing', 1, ['archived' => true]);
        $this->freshControllers();
        $res = $this->get('/api/inventory/export?columns=id,name,quantity,category,isrequired', $this->auth($this->custodian));
        $res->assertStatus(200);
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', $res->headers->get('Content-Disposition'));
        $csv = $res->streamedContent();
        $this->assertStringStartsWith('ID,Name,"Current Count",Category,Required', $csv);
        $this->assertStringContainsString('Chef Knife', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringNotContainsString('Archived Thing', $csv);
    }

    public function test_staff_item_list_with_limit_zero_is_not_a_500(): void
    {
        // BUG: getItems (InventoryController.php:546) computes ceil($total / $limit) with limit straight from
        // the query string, so ?limit=0 is a DivisionByZeroError (500). The same pattern is in getArchivedItems,
        // getDeletedItems, getActivityLogs and DonationAndObligationController::getDonations.
        $res = $this->getJson('/api/inventory/items?limit=0', $this->auth($this->custodian));
        $this->assertLessThan(500, $res->status(), 'items?limit=0: ' . substr(json_encode($this->decrypt($res)), 0, 200));
    }

    public function test_movement_period_with_unparseable_date_is_not_a_500(): void
    {
        // BUG: getMovements (InventoryController.php:726) passes ?from straight to Carbon::parse, so an unparseable
        // date throws and returns 500 instead of a 4xx (same for activity-logs startDate/endDate).
        $res = $this->getJson('/api/inventory/movements?from=not-a-date', $this->auth($this->custodian));
        $this->assertLessThan(500, $res->status(), 'movements?from=garbage: ' . substr(json_encode($this->decrypt($res)), 0, 200));
    }

    public function test_staff_item_list_and_movement_period_read_back(): void
    {
        $this->ok('POST', "/api/inventory/items/{$this->itemId}/adjust", ['change' => 2, 'reason' => 'Found two'], $this->custodian);
        $list = $this->read('/api/inventory/items?search=chef', $this->instructor);
        $this->assertSame(1, $list['total']);
        $this->assertSame(12, $list['items'][0]['available']);
        $this->assertSame(['Chef Knife'], array_column($this->read('/api/inventory/items?category=Knives')['items'], 'name'));
        $period = $this->read('/api/inventory/movements?type=adjustment', $this->admin)['movements'];
        $this->assertCount(1, $period);
        $this->assertSame('Found two', $period[0]['reason']);
        $this->read('/api/inventory/items/999999', null, 404);
    }
}

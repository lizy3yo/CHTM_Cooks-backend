<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\ReplacementObligation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Calls every GET route in routes/api.php as every role against a realistic
 * dataset (built through the real API where practical) and checks: no 500s,
 * signed-out callers get 401, roles get in where they should and are refused
 * where they should be, and no one sees other people's data.
 *
 * The route x role matrix is printed to STDERR.
 */
class SystemReadSweepTest extends TestCase
{
    use RefreshDatabase;

    private User $instA;
    private User $instB;
    private User $stuA1;
    private User $stuA2;
    private User $stuB1;
    private User $custodian;
    private User $admin;
    private User $superadmin;

    private int $classA;
    private int $classB;
    private string $codeA = 'CK-ALPHA';
    private string $codeB = 'CK-BRAVO';
    private int $panId;
    private int $knifeId;
    private int $potId;
    private string $day;

    /** Ids the sweep substitutes. */
    private array $ids = [];

    /** Errors logged during the current call. */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            if (in_array($e->level, ['error', 'critical', 'alert', 'emergency'], true)) {
                $this->logged[] = substr($e->message, 0, 400);
            }
        });

        $this->day = Carbon::today('Asia/Manila')->addDays(2)->toDateString();

        // ── people and classes ───────────────────────────────────────────────
        $this->instA = $this->user('instructor', 'Ignacio', 'Alphaprof', 'ignacio.alphaprof@example.test');
        $this->instB = $this->user('instructor', 'Isabel', 'Bravoprof', 'isabel.bravoprof@example.test');
        $this->stuA1 = $this->user('student', 'Andrea', 'Alphaone', 'andrea.alphaone@example.test');
        $this->stuA2 = $this->user('student', 'Arturo', 'Alphatwo', 'arturo.alphatwo@example.test');
        $this->stuB1 = $this->user('student', 'Bianca', 'Bravoone', 'bianca.bravoone@example.test');
        $this->custodian = $this->user('custodian', 'Celia', 'Custos', 'celia.custos@example.test');
        $this->admin = $this->user('admin', 'Adam', 'Adminson', 'adam.adminson@example.test');
        $this->superadmin = $this->user('superadmin', 'Sofia', 'Superson', 'sofia.superson@example.test');

        $this->classA = $this->classCode($this->codeA, $this->instA, [$this->stuA1, $this->stuA2]);
        $this->classB = $this->classCode($this->codeB, $this->instB, [$this->stuB1]);

        // ── categories and items through the API ─────────────────────────────
        foreach (['Bakeware', 'Knives', 'Cookware'] as $cat) {
            $this->send('POST', '/api/inventory/categories', ['name' => $cat], $this->custodian)->assertSuccessful();
        }
        $this->panId = $this->item('Sheet Pan', 'Bakeware', 30, 250);
        $this->knifeId = $this->item('Chef Knife', 'Knives', 20, 480);
        $this->potId = $this->item('Stock Pot', 'Cookware', 10, 1200);

        // ── requests through the API ─────────────────────────────────────────
        // A1 (class A) and B1 (class B): borrowed, returned, 1 damaged -> case.
        $reqA1 = $this->lifecycle($this->stuA1, $this->classA, $this->instA, 'PURPOSE-A1 practical');
        $reqB1 = $this->lifecycle($this->stuB1, $this->classB, $this->instB, 'PURPOSE-B1 practical');
        // A2 (class A): pending.
        $pendingA2 = $this->createdId($this->createRequest($this->stuA2, $this->classA, 'PURPOSE-A2 pending', $this->potId, 1)->assertStatus(201));

        // ── past-dated and other states inserted directly ────────────────────
        $past = Carbon::now()->subDays(10);
        $approvedA1 = $this->dbRequest($this->stuA1, $this->classA, $this->instA, 'approved_instructor', 'PURPOSE-A1 approved', ['approved_at' => now()]);
        $readyB1 = $this->dbRequest($this->stuB1, $this->classB, $this->instB, 'ready_for_pickup', 'PURPOSE-B1 ready', ['approved_at' => now(), 'released_at' => now()]);
        $overdueA2 = $this->dbRequest($this->stuA2, $this->classA, $this->instA, 'borrowed', 'PURPOSE-A2 overdue', [
            'borrow_date' => Carbon::now()->subDays(5), 'return_date' => Carbon::now()->subDays(2),
            'approved_at' => Carbon::now()->subDays(6), 'released_at' => Carbon::now()->subDays(5), 'picked_up_at' => Carbon::now()->subDays(5),
            'custodian_id' => $this->custodian->id,
        ]);
        $borrowedB1 = $this->dbRequest($this->stuB1, $this->classB, $this->instB, 'borrowed', 'PURPOSE-B1 borrowed', [
            'borrow_date' => Carbon::now()->subDay(), 'return_date' => Carbon::now()->addDays(2), 'picked_up_at' => Carbon::now()->subDay(),
            'custodian_id' => $this->custodian->id,
        ]);
        $returnedA1 = $this->dbRequest($this->stuA1, $this->classA, $this->instA, 'returned', 'PURPOSE-A1 returned', [
            'borrow_date' => $past, 'return_date' => $past->copy()->addDay(), 'picked_up_at' => $past, 'returned_at' => $past->copy()->addDay(),
            'custodian_id' => $this->custodian->id,
        ]);
        $rejectedB1 = $this->dbRequest($this->stuB1, $this->classB, $this->instB, 'rejected', 'PURPOSE-B1 declined', ['rejected_at' => now(), 'reject_reason' => 'Not for this class']);
        $cancelledA1 = $this->dbRequest($this->stuA1, $this->classA, $this->instA, 'cancelled', 'PURPOSE-A1 cancelled', ['cancelled_at' => now()]);

        // ── walk-ins ─────────────────────────────────────────────────────────
        // A2 walk-in for class A, returned with 1 damaged -> walk-in case.
        $wA2 = $this->walkIn('Arturo Alphatwo', $this->stuA2, $this->codeA, $this->knifeId, 2);
        $this->send('POST', "/api/walk-in-transactions/{$wA2}/return", [
            'items' => [['itemId' => (string) $this->knifeId, 'inspectionStatus' => 'damaged', 'replacementQuantity' => 1, 'notes' => 'Chipped edge']],
        ], $this->custodian)->assertStatus(200);
        // A guest walk-in for class B, still out.
        $wGuest = $this->walkIn('Guest Bravowalker', null, $this->codeB, $this->panId, 2);

        // ── donation, physical count, ticket, notifications ──────────────────
        $this->send('POST', '/api/donations', [
            'donorName' => 'Donor Hotel Inc.', 'inventoryAction' => 'add_to_existing', 'inventoryItemId' => $this->potId,
            'quantity' => 4, 'purpose' => 'Laboratory use', 'date' => Carbon::now()->toIso8601String(), 'unitCost' => 1100,
        ], $this->custodian)->assertSuccessful();
        $this->send('POST', '/api/inventory/counts', [
            'lines' => [['itemId' => $this->knifeId, 'counted' => 15, 'reason' => 'Counted after lab week']],
            'scopeLabel' => 'Knives shelf', 'notes' => 'Monthly count',
        ], $this->custodian)->assertSuccessful();
        $this->send('POST', '/api/support', ['subject' => 'TICKET-A1 help', 'message' => 'My request is stuck'], $this->stuA1)->assertStatus(201);
        $this->send('POST', '/api/support', ['subject' => 'TICKET-B1 help', 'message' => 'Question about my case'], $this->stuB1)->assertStatus(201);
        $this->send('POST', '/api/support', ['subject' => 'TICKET-INSTA help', 'message' => 'Instructor question'], $this->instA)->assertStatus(201);

        $this->ids = [
            'reqA1' => $reqA1, 'reqB1' => $reqB1, 'pendingA2' => $pendingA2,
            'approvedA1' => $approvedA1, 'readyB1' => $readyB1, 'overdueA2' => $overdueA2, 'borrowedB1' => $borrowedB1,
            'returnedA1' => $returnedA1, 'rejectedB1' => $rejectedB1, 'cancelledA1' => $cancelledA1,
            'caseA1' => ReplacementObligation::where('borrow_request_id', $reqA1)->value('id'),
            'caseB1' => ReplacementObligation::where('borrow_request_id', $reqB1)->value('id'),
            'caseWalkInA2' => ReplacementObligation::whereNull('borrow_request_id')->value('id'),
            'donation' => DB::table('donations')->value('id'),
            'count' => DB::table('stock_counts')->value('id'),
            'walkInA2' => $wA2, 'walkInGuest' => $wGuest,
        ];
        foreach (['caseA1', 'caseB1', 'caseWalkInA2', 'donation', 'count'] as $k) {
            $this->assertNotNull($this->ids[$k], "Dataset: {$k} was not created");
        }
        $this->assertGreaterThan(0, DB::table('notifications')->where('user_id', $this->stuA1->id)->count(), 'Dataset: A1 has notifications');
        $this->assertGreaterThan(0, DB::table('notifications')->where('user_id', $this->stuB1->id)->count(), 'Dataset: B1 has notifications');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function user(string $role, string $first, string $last, string $email): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'first_name' => $first, 'last_name' => $last, 'email' => $email]);
    }

    private function classCode(string $code, User $instructor, array $students): int
    {
        $id = DB::table('class_codes')->insertGetId([
            'code' => $code, 'course_code' => $code, 'course_name' => 'Kitchen Basics ' . $code,
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $id, 'user_id' => $instructor->id]);
        foreach ($students as $s) {
            DB::table('class_code_student')->insert(['class_code_id' => $id, 'user_id' => $s->id]);
        }
        return $id;
    }

    private function item(string $name, string $category, int $qty, float $price): int
    {
        $res = $this->send('POST', '/api/inventory/items', [
            'name' => $name, 'category' => $category, 'toolsOrEquipment' => 'Equipment',
            'quantity' => $qty, 'unitPrice' => $price,
        ], $this->custodian)->assertSuccessful();
        $data = $this->decrypt($res);
        $id = $data['id'] ?? $data['item']['id'] ?? $data['data']['id'] ?? null;
        return (int) ($id ?? DB::table('inventory_items')->where('name', $name)->value('id'));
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
        $data = json_decode($response->getContent(), true);
        if (!is_array($data)) {
            return [];
        }
        if (!isset($data['payload'])) {
            return $data;
        }
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $plain = openssl_decrypt(base64_decode($data['payload']), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, base64_decode($data['iv']), base64_decode($data['tag']));
        return json_decode($plain, true) ?? [];
    }

    /** The response as readable text (decrypted JSON, or the raw body for files). */
    private function bodyText($response): string
    {
        $data = $this->decrypt($response);
        if ($data !== []) {
            return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $content = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            ? $response->streamedContent()
            : (string) $response->getContent();
        // A live stream lifts the time cap to its own short window; put the
        // test run back to no cap so the rest of the sweep is not cut off.
        @set_time_limit(0);
        return $content;
    }

    private function send(string $method, string $uri, array $body, User $as)
    {
        $this->freshControllers();
        return $this->json($method, $uri, $this->encrypt($body), $this->auth($as));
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

    private function createRequest(User $student, int $classId, string $purpose, int $itemId, int $qty)
    {
        return $this->send('POST', '/api/borrow-requests', [
            'classCodeId' => $classId,
            'purpose' => $purpose,
            'borrowDate' => $this->day . 'T08:00:00+08:00',
            'returnDate' => $this->day . 'T17:00:00+08:00',
            'items' => [['itemId' => $itemId, 'quantity' => $qty]],
        ], $student);
    }

    private function createdId($response): int
    {
        $data = $this->decrypt($response);
        return (int) ($data['id'] ?? $data['request']['id'] ?? $data['data']['id']);
    }

    /** Request -> approve -> release -> pickup -> return -> inspect (1 damaged). */
    private function lifecycle(User $student, int $classId, User $instructor, string $purpose): int
    {
        $id = $this->createdId($this->createRequest($student, $classId, $purpose, $this->panId, 3)->assertStatus(201));
        $this->send('POST', "/api/borrow-requests/{$id}/approve", [], $instructor)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$id}/release", [], $this->custodian)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$id}/pickup", [], $this->custodian)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$id}/return", [], $student)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$id}/inspect-items", [
            'items' => [['itemId' => $this->panId, 'status' => 'damaged', 'damagedQuantity' => 1, 'missingQuantity' => 0, 'notes' => 'Warped']],
        ], $this->custodian)->assertStatus(200);
        return $id;
    }

    private function dbRequest(User $student, int $classId, User $instructor, string $status, string $purpose, array $attrs = []): int
    {
        $req = BorrowRequest::create(array_merge([
            'student_id' => $student->id,
            'instructor_id' => $instructor->id,
            'class_code_id' => $classId,
            'purpose' => $purpose,
            'borrow_date' => Carbon::parse($this->day . ' 08:00:00', 'Asia/Manila'),
            'return_date' => Carbon::parse($this->day . ' 17:00:00', 'Asia/Manila'),
            'status' => $status,
            'created_by' => $student->id,
        ], $attrs));
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->knifeId,
            'name' => 'Chef Knife', 'quantity' => 1, 'category' => 'Knives',
        ]);
        return $req->id;
    }

    private function walkIn(string $name, ?User $student, string $classCode, int $itemId, int $qty): string
    {
        $res = $this->send('POST', '/api/walk-in-transactions', array_filter([
            'studentName' => $name,
            'studentUserId' => $student?->id,
            'email' => $student?->email,
            'classCode' => $classCode,
            'purpose' => 'Walk-in for ' . $classCode,
            'returnDate' => $this->day . 'T17:00:00+08:00',
            'items' => [['itemId' => $itemId, 'name' => 'Item ' . $itemId, 'quantity' => $qty]],
        ], fn ($v) => $v !== null), $this->custodian)->assertStatus(201);
        $data = $this->decrypt($res);
        return (string) ($data['reference'] ?? $data['id'] ?? $data['walkIn']['id']);
    }

    // ── route specs ──────────────────────────────────────────────────────────

    private const ROLES = ['student', 'instructor', 'custodian', 'admin', 'superadmin'];

    private function actor(string $role): User
    {
        return match ($role) {
            'student' => $this->stuA1,
            'instructor' => $this->instA,
            'custodian' => $this->custodian,
            'admin' => $this->admin,
            'superadmin' => $this->superadmin,
        };
    }

    /** ok = must be 2xx, deny = must be 403/404, any = only "no 500". */
    private function rule(string $student, string $instructor, string $custodian, string $admin, string $superadmin): array
    {
        return compact('student', 'instructor', 'custodian', 'admin', 'superadmin');
    }

    /**
     * Variants to call per route: [label, url, expectations].
     * Returns null for an unknown route (the sweep fails so new routes get covered).
     */
    private function variants(string $uri): ?array
    {
        $ALL = $this->rule('ok', 'ok', 'ok', 'ok', 'ok');
        $STAFF = $this->rule('deny', 'ok', 'ok', 'ok', 'ok');
        $SUPER = $this->rule('deny', 'deny', 'deny', 'any', 'ok'); // admin: superadmin-only is by design, noted not flagged
        $i = $this->ids;
        $d1 = $this->day;
        $d2 = Carbon::parse($this->day)->addDay()->toDateString();
        $from = Carbon::now()->subMonth()->toDateString();
        $to = Carbon::now()->addDays(7)->toDateString();
        $month = Carbon::now()->format('Y-m');
        $reportQs = ['', '?period=week', '?period=month', '?period=semester', "?period=month&from={$from}&to={$to}"];
        $scopedB = "?period=month&class_code_id={$this->classB}&student_id={$this->stuB1->id}&instructor_id={$this->instB->id}";
        $reports = function (string $path, array $extra = []) use ($STAFF, $reportQs, $scopedB) {
            $out = [];
            foreach (array_merge($reportQs, $extra) as $q) {
                $out[] = [$path . $q, $path . $q, $STAFF];
            }
            $out[] = [$path . ' [filter=classB]', $path . $scopedB, $STAFF];
            return $out;
        };

        return match ($uri) {
            'auth/me', 'auth/profile' => [[$uri, $uri, $ALL]],
            'auth/verify-email' => [
                [$uri . ' (no token)', $uri, $this->rule('any', 'any', 'any', 'any', 'any')],
                [$uri . '?token=bogus', $uri . '?token=bogus', $this->rule('any', 'any', 'any', 'any', 'any')],
            ],
            'borrow-requests' => [
                [$uri, $uri, $ALL],
                [$uri . '?page=1&limit=1000', $uri . '?page=1&limit=1000', $ALL],
                [$uri . '?status=borrowed&search=Pan', $uri . '?status=borrowed&search=Pan', $ALL],
                [$uri . '?statuses=pending_instructor,approved_instructor', $uri . '?statuses=pending_instructor,approved_instructor', $ALL],
                [$uri . '?search=Bravoone', $uri . '?search=Bravoone', $ALL],
                [$uri . "?from={$from}&to={$to}&sortBy=returnDate", $uri . "?from={$from}&to={$to}&sortBy=returnDate", $ALL],
            ],
            'borrow-requests/{id}' => [
                ['borrow-requests/{A1 own}', "borrow-requests/{$i['reqA1']}", $ALL],
                ['borrow-requests/{A2 overdue}', "borrow-requests/{$i['overdueA2']}", $this->rule('deny', 'ok', 'ok', 'ok', 'ok')],
                ['borrow-requests/{B1 classB}', "borrow-requests/{$i['reqB1']}", $this->rule('deny', 'deny', 'ok', 'ok', 'ok')],
                ['borrow-requests/{B1 declined}', "borrow-requests/{$i['rejectedB1']}", $this->rule('deny', 'deny', 'ok', 'ok', 'ok')],
                ['borrow-requests/{99999}', 'borrow-requests/99999', $this->rule('deny', 'deny', 'deny', 'deny', 'deny')],
            ],
            'borrow-requests/{id}/availability' => [
                ['borrow-requests/{A1 approved}/availability', "borrow-requests/{$i['approvedA1']}/availability", $this->rule('any', 'ok', 'ok', 'ok', 'ok')],
                ['borrow-requests/{A2 pending}/availability', "borrow-requests/{$i['pendingA2']}/availability", $this->rule('deny', 'ok', 'ok', 'ok', 'ok')],
                ['borrow-requests/{B1 ready}/availability', "borrow-requests/{$i['readyB1']}/availability", $this->rule('deny', 'deny', 'ok', 'ok', 'ok')],
            ],
            'borrow-settings', 'courses', 'class-codes/my-classes', 'dashboard/stats', 'notifications',
            'support', 'stream/signature', 'inventory/categories' => [[$uri, $uri, $ALL]],
            'cart' => [[$uri, $uri, $this->rule('ok', 'any', 'any', 'any', 'any')]],
            'class-codes', 'class-codes/stats' => [[$uri, $uri, $STAFF], [$uri . '?page=1&limit=50&search=CK', $uri . '?page=1&limit=50&search=CK', $STAFF]],
            'class-codes/{id}' => [
                ['class-codes/{A}', "class-codes/{$this->classA}", $STAFF],
                ['class-codes/{B}', "class-codes/{$this->classB}", $this->rule('deny', 'any', 'ok', 'ok', 'ok')],
            ],
            'dashboard/instructor' => [[$uri, $uri, $this->rule('deny', 'ok', 'deny', 'deny', 'deny')]],
            'dashboard/student' => [[$uri, $uri, $this->rule('ok', 'deny', 'deny', 'deny', 'deny')]],
            'dashboard/superadmin' => [[$uri, $uri, $SUPER]],
            'dashboard/operations' => [[$uri, $uri, $this->rule('deny', 'any', 'ok', 'ok', 'ok')]],
            'student-statistics' => [[$uri, $uri, $this->rule('ok', 'deny', 'deny', 'deny', 'deny')], [$uri . '?period=30d', $uri . '?period=30d', $this->rule('ok', 'deny', 'deny', 'deny', 'deny')]],
            'donations' => [[$uri, $uri, $STAFF], [$uri . '?page=1&limit=20&search=Pot', $uri . '?page=1&limit=20&search=Pot', $STAFF]],
            'donations/{id}' => [['donations/{id}', "donations/{$i['donation']}", $STAFF], ['donations/{99999}', 'donations/99999', $this->rule('deny', 'deny', 'deny', 'deny', 'deny')]],
            'inventory/catalog' => [
                [$uri, $uri, $ALL],
                [$uri . '?dates=d1,d2', $uri . "?dates={$d1},{$d2}", $ALL],
                [$uri . '?page=1&limit=200&search=Pan&category=Bakeware', $uri . '?page=1&limit=200&search=Pan&category=Bakeware', $ALL],
                [$uri . '?limit=500', $uri . '?limit=500', $ALL],
            ],
            'inventory/items' => [
                [$uri, $uri, $STAFF],
                [$uri . '?page=1&limit=50&search=Knife&category=Knives', $uri . '?page=1&limit=50&search=Knife&category=Knives', $STAFF],
                [$uri . '?includeArchived=1&sortBy=name', $uri . '?includeArchived=1&sortBy=name', $STAFF],
            ],
            'inventory/items/{id}' => [['inventory/items/{pan}', "inventory/items/{$this->panId}", $STAFF], ['inventory/items/{99999}', 'inventory/items/99999', $this->rule('deny', 'deny', 'deny', 'deny', 'deny')]],
            'inventory/items/{id}/movements' => [['inventory/items/{knife}/movements', "inventory/items/{$this->knifeId}/movements", $STAFF]],
            'inventory/movements' => [[$uri, $uri, $STAFF], [$uri . "?from={$from}&to={$to}&type=borrowed&page=1&limit=50", $uri . "?from={$from}&to={$to}&type=borrowed&page=1&limit=50", $STAFF]],
            'inventory/activity-logs' => [[$uri, $uri, $STAFF], [$uri . '?page=1&limit=50&entityType=item', $uri . '?page=1&limit=50&entityType=item', $STAFF]],
            'inventory/required', 'inventory/archived', 'inventory/deleted', 'inventory/export', 'inventory/borrowers' => [[$uri, $uri, $STAFF]],
            'inventory/counts' => [[$uri, $uri, $STAFF], [$uri . '?status=submitted', $uri . '?status=submitted', $STAFF]],
            'inventory/counts/{id}' => [['inventory/counts/{id}', "inventory/counts/{$i['count']}", $STAFF]],
            'replacement-obligations' => [
                [$uri, $uri, $ALL],
                [$uri . '?status=pending&page=1&limit=50', $uri . '?status=pending&page=1&limit=50', $ALL],
                [$uri . "?studentId={$this->stuB1->id}", $uri . "?studentId={$this->stuB1->id}", $ALL],
            ],
            'replacement-obligations/{id}' => [
                ['replacement-obligations/{A1 own}', "replacement-obligations/{$i['caseA1']}", $ALL],
                ['replacement-obligations/{B1 classB}', "replacement-obligations/{$i['caseB1']}", $this->rule('deny', 'deny', 'ok', 'ok', 'ok')],
                ['replacement-obligations/{walk-in A2 classA}', "replacement-obligations/{$i['caseWalkInA2']}", $this->rule('deny', 'any', 'ok', 'ok', 'ok')],
            ],
            'reports/analytics', 'reports/analytics/summary', 'reports/register', 'reports/outstanding',
            'reports/damage', 'reports/donations', 'reports/student-incidents' => $reports($uri, match ($uri) {
                'reports/register' => ['?kind=walk_in&status=all&sort=oldest&page=1&per_page=25&search=Alpha', '?kind=request'],
                'reports/outstanding', 'reports/damage', 'reports/donations' => ['?page=1&per_page=25&search=a'],
                'reports/student-incidents' => ["?class_code_id={$this->classA}&search=Alpha"],
                default => [],
            }),
            'reports/people' => array_merge($reports($uri), [
                [$uri . '?view=classes', $uri . '?view=classes', $STAFF],
                [$uri . '?view=instructors', $uri . '?view=instructors', $this->rule('deny', 'any', 'ok', 'ok', 'ok')],
                [$uri . '?view=staff', $uri . '?view=staff', $this->rule('deny', 'any', 'ok', 'ok', 'ok')],
            ]),
            'reports/analytics/export' => [
                [$uri, $uri, $STAFF],
                [$uri . '?period=month&sections=summary', $uri . '?period=month&sections=summary', $STAFF],
            ],
            'reports/analytics/signature' => [[$uri, $uri, $STAFF]],
            'reports/inventory-variance', 'reports/returned-items' => [
                [$uri, $uri, $STAFF],
                [$uri . "?month={$month}", $uri . "?month={$month}", $STAFF],
                [$uri . "?from={$from}&to={$to}", $uri . "?from={$from}&to={$to}", $STAFF],
            ],
            'reports/student-incidents/{studentId}' => [
                ['reports/student-incidents/{A1}', "reports/student-incidents/{$this->stuA1->id}", $STAFF],
                ['reports/student-incidents/{B1}', "reports/student-incidents/{$this->stuB1->id}", $this->rule('deny', 'deny', 'ok', 'ok', 'ok')],
            ],
            'security/audit', 'security/failed-logins', 'security/sessions', 'security/settings',
            'system-data', 'system-data/reset-preview' => [[$uri, $uri, $SUPER]],
            'system-data/backup/{table}' => [['system-data/backup/{table}', 'system-data/backup/borrow_requests', $SUPER]],
            'auth/audit-events', 'audit/request-events' => [[$uri, $uri, $SUPER], [$uri . '?page=1&limit=20', $uri . '?page=1&limit=20', $SUPER]],
            'users' => [
                [$uri, $uri, $STAFF],
                [$uri . '?role=student&page=1&limit=50', $uri . '?role=student&page=1&limit=50', $STAFF],
                [$uri . '?search=Bravoone', $uri . '?search=Bravoone', $STAFF],
            ],
            'users/{id}' => [
                ['users/{A1}', "users/{$this->stuA1->id}", $STAFF],
                ['users/{B1}', "users/{$this->stuB1->id}", $this->rule('deny', 'deny', 'ok', 'ok', 'ok')],
                // Instructors see only their own students (UserController::scopeVisibleUsers), by design.
                ['users/{custodian}', "users/{$this->custodian->id}", $this->rule('deny', 'any', 'ok', 'ok', 'ok')],
            ],
            'walk-in-transactions' => [
                [$uri, $uri, $STAFF],
                [$uri . '?status=borrowed&search=Guest&limit=50', $uri . '?status=borrowed&search=Guest&limit=50', $STAFF],
            ],
            default => null,
        };
    }

    /**
     * Text that must not appear in a response to this role. Entries starting
     * with "/" are regular expressions (request codes, e.g. REQ-7 but not REQ-70).
     */
    private function leakMarkers(string $role): array
    {
        $person = fn (User $u) => [$u->email, $u->last_name];
        $code = fn (string $k) => '/REQ-0*' . $this->ids[$k] . '(?!\d)/';
        $classB = array_map($code, ['reqB1', 'readyB1', 'borrowedB1', 'rejectedB1']);
        return match ($role) {
            // A1 must not see other students, their requests, walk-ins, tickets or donors.
            'student' => array_merge(
                $person($this->stuA2), $person($this->stuB1), $classB,
                array_map($code, ['pendingA2', 'overdueA2']),
                ['PURPOSE-A2', 'PURPOSE-B1', 'Guest Bravowalker', $this->ids['walkInGuest'], $this->ids['walkInA2'], 'TICKET-B1', 'TICKET-INSTA', 'Donor Hotel'],
            ),
            // Instructor A must not see class B's student, requests, walk-ins or anyone's tickets.
            'instructor' => array_merge($person($this->stuB1), $classB,
                ['PURPOSE-B1', 'Guest Bravowalker', $this->ids['walkInGuest'], 'TICKET-B1', 'TICKET-A1']),
            default => [],
        };
    }

    private function findMarker(string $text, string $marker): ?int
    {
        if ($marker === '') {
            return null;
        }
        if ($marker[0] === '/') {
            return preg_match($marker . 'i', $text, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : null;
        }
        $pos = stripos($text, $marker);
        return $pos === false ? null : $pos;
    }

    /**
     * Findings already covered by a dedicated failing test below; the sweep
     * lists them but does not fail on them, so it catches new problems only.
     */
    private const KNOWN = [
        // BUG: test_bug_every_instructor_is_notified_of_every_request
        '/^LEAK notifications as instructor:/',
        // BUG: test_bug_inventory_variance_report_is_not_scoped_for_instructors
        '/^LEAK reports\/inventory-variance\S* as instructor:/',
        // BUG: test_bug_stock_history_names_walk_in_borrowers_of_other_classes
        '/^LEAK inventory\/(movements|activity-logs)\S* as instructor:/',
        // BUG: test_bug_analytics_filter_label_names_a_student_outside_the_instructors_classes
        '/^LEAK reports\/analytics(\/summary)? \[filter=classB\] as instructor:/',
    ];

    // ── the sweep ────────────────────────────────────────────────────────────

    public function test_every_get_route_for_every_role(): void
    {
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'api/'))
            ->map(fn ($r) => substr($r->uri(), 4))
            ->unique()->sort()->values();

        $matrix = [];   // label => [role => status]
        $problems = []; // human-readable findings
        $skipped = [];

        foreach ($routes as $uri) {
            // Streams hold the connection open: only check they refuse signed-out callers.
            if ($uri === 'stream' || str_ends_with($uri, '/stream')) {
                $res = $this->getJson('/api/' . $uri);
                $matrix[$uri . ' [SSE]'] = ['anon' => $res->getStatusCode(), 'student' => '-', 'instructor' => '-', 'custodian' => '-', 'admin' => '-', 'superadmin' => '-'];
                if ($res->getStatusCode() !== 401) {
                    $problems[] = "SIGNED-OUT {$uri}: expected 401, got {$res->getStatusCode()}";
                }
                if ($uri === 'users/stream') {
                    $s = $this->getJson('/api/' . $uri, $this->auth($this->stuA1));
                    $matrix[$uri . ' [SSE]']['student'] = $s->getStatusCode();
                    if ($s->getStatusCode() !== 403) {
                        $problems[] = "WRONG-ALLOW users/stream as student: {$s->getStatusCode()}";
                    }
                }
                $skipped[] = $uri;
                continue;
            }

            $variants = $this->variants($uri);
            if ($variants === null) {
                $problems[] = "UNCOVERED route api/{$uri}: add it to variants()";
                continue;
            }

            foreach ($variants as [$label, $url, $expect]) {
                $row = [];
                // Signed out.
                $this->logged = [];
                $res = $this->getJson('/api/' . $url);
                $row['anon'] = $res->getStatusCode();
                if ($uri !== 'auth/verify-email' && $res->getStatusCode() !== 401) {
                    $problems[] = "SIGNED-OUT {$label}: expected 401, got {$res->getStatusCode()}";
                }
                if ($res->getStatusCode() >= 500) {
                    $problems[] = $this->crash($label, 'anon', $res);
                }

                foreach (self::ROLES as $role) {
                    $this->logged = [];
                    $res = $this->getJson('/api/' . $url, $this->auth($this->actor($role)));
                    $status = $res->getStatusCode();
                    $mark = '';

                    if ($status >= 500) {
                        $problems[] = $this->crash($label, $role, $res);
                        $mark = '!';
                    } elseif ($expect[$role] === 'ok' && ($status < 200 || $status >= 300)) {
                        $problems[] = "WRONG-REFUSAL {$label} as {$role}: {$status} " . substr($this->bodyText($res), 0, 200);
                        $mark = '!';
                    } elseif ($expect[$role] === 'deny' && $status >= 200 && $status < 300) {
                        $problems[] = "WRONG-ALLOW {$label} as {$role}: {$status} " . substr($this->bodyText($res), 0, 160);
                        $mark = '!';
                    }

                    if ($status >= 200 && $status < 300) {
                        $text = $this->bodyText($res);
                        foreach ($this->leakMarkers($role) as $marker) {
                            if (($pos = $this->findMarker($text, $marker)) !== null) {
                                $ctx = substr($text, max(0, $pos - 120), 260);
                                $problems[] = "LEAK {$label} as {$role}: contains '{$marker}' … {$ctx}";
                                $mark = $mark ?: 'L';
                            }
                        }
                    }
                    $row[$role] = $status . $mark;
                }
                $matrix[$label] = $row;
            }
        }

        $known = array_values(array_filter($problems, fn ($p) => collect(self::KNOWN)->contains(fn ($re) => preg_match($re, $p))));
        $new = array_values(array_diff($problems, $known));
        $this->printMatrix($matrix, $new, $skipped, $known);
        $this->assertSame([], $new, "Problems found:\n" . implode("\n", $new));
    }

    /**
     * Bad paging or date parameters (a hand-edited URL, a stale client) must
     * get a 4xx or be clamped, never a 500.
     *
     * BUG: unparseable from/to dates reach Carbon::parse unguarded and 500:
     * BorrowRequestController::list (lines ~388/391),
     * AnalyticsReportController::getPeriodRange (line ~49/53, used by the
     * analytics endpoints and ReportTablesController::context),
     * StudentIncidentReportController::range (line ~122).
     * (limit=0 / negative limit also crashed with DivisionByZeroError and an
     * SQL "offset" error on the first run; those were fixed in the working
     * tree while this sweep was running, and stay covered here.)
     */
    public function test_bug_bad_paging_and_date_parameters_do_not_crash(): void
    {
        $urls = [
            'borrow-requests?limit=0', 'borrow-requests?page=0', 'borrow-requests?page=-1&limit=-5', 'borrow-requests?from=notadate',
            'inventory/catalog?dates=notadate', 'inventory/catalog?limit=0&page=0', 'inventory/items?page=0&limit=0',
            'reports/analytics?period=month&from=notadate&to=alsonot', 'reports/register?per_page=0&page=0', 'reports/inventory-variance?month=2026-13',
            'reports/returned-items?from=notadate', 'replacement-obligations?limit=0&page=0', 'donations?limit=0&page=0',
            'walk-in-transactions?limit=0', 'users?limit=0&page=0', 'class-codes?limit=0&page=0', 'notifications?limit=0&skip=-1',
            'inventory/movements?from=notadate', 'reports/student-incidents?from=notadate', 'security/audit?limit=0&page=0',
            'reports/analytics/summary?from=notadate', 'reports/register?from=notadate', 'reports/people?to=notadate',
            'reports/analytics/export?from=notadate', 'reports/student-incidents/' . $this->stuA1->id . '?from=notadate',
        ];
        $crashes = [];
        $rows = [];
        foreach ($urls as $url) {
            $role = str_starts_with($url, 'security/') ? 'superadmin' : 'custodian';
            $this->logged = [];
            $res = $this->getJson('/api/' . $url, $this->auth($this->actor($role)));
            $rows[] = str_pad($url, 60) . " as {$role}: " . $res->getStatusCode();
            if ($res->getStatusCode() >= 500) {
                $crashes[] = $this->crash($url, $role, $res);
            }
        }
        fwrite(STDERR, "\n[bad parameters]\n" . implode("\n", $rows) . "\n");
        $this->assertSame([], $crashes, implode("\n", $crashes));
    }

    // ── scoping, checked on the structured data ──────────────────────────────

    public function test_lists_are_scoped_to_the_instructors_classes_and_the_students_own_records(): void
    {
        $get = fn (string $url, User $as) => $this->decrypt($this->getJson('/api/' . $url, $this->auth($as))->assertStatus(200));
        $classARequests = BorrowRequest::where('class_code_id', $this->classA)->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();

        // Instructor A: requests, cases, walk-ins of class A only.
        $reqs = collect($get('borrow-requests?limit=1000', $this->instA)['requests']);
        $this->assertSame($classARequests, $reqs->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all());
        $cases = collect($get('replacement-obligations', $this->instA)['obligations'])->pluck('id')->map(fn ($id) => (string) $id);
        $this->assertNotContains((string) $this->ids['caseB1'], $cases->all());
        $this->assertContains((string) $this->ids['caseA1'], $cases->all());
        $walkIns = collect($get('walk-in-transactions', $this->instA)['walkIns'])->pluck('id')->all();
        $this->assertSame([$this->ids['walkInA2']], $walkIns);
        $users = collect($get('users?limit=100', $this->instA)['users'] ?? [])->pluck('id')->map(fn ($id) => (string) $id)->sort()->values()->all();
        $this->assertSame(collect([$this->stuA1->id, $this->stuA2->id])->map(fn ($id) => (string) $id)->sort()->values()->all(), $users);

        // Student A1: own requests, cases, tickets only.
        $mine = collect($get('borrow-requests?limit=1000', $this->stuA1)['requests']);
        $this->assertSame([(string) $this->stuA1->id], $mine->pluck('studentId')->map(fn ($id) => (string) $id)->unique()->values()->all());
        $this->assertSame([(string) $this->ids['caseA1']], collect($get('replacement-obligations', $this->stuA1)['obligations'])->pluck('id')->map(fn ($id) => (string) $id)->all());
        $tickets = $get('support', $this->stuA1);
        $subjects = collect($tickets['tickets'] ?? $this->firstList($tickets))->pluck('subject')->all();
        $this->assertSame(['TICKET-A1 help'], $subjects);
    }

    // ── leaks found by the sweep ─────────────────────────────────────────────

    /**
     * BUG: NotificationService::getRecipients (app/Services/NotificationService.php
     * ~line 254) sends 'submitted', 'cancelled' and 'appealed' notifications (and
     * emails) to EVERY active instructor, not the request's instructor. Instructor
     * A is told about class B's request, with the student's name in metadata, and
     * its link opens a request they get 403 on.
     */
    public function test_bug_every_instructor_is_notified_of_every_request(): void
    {
        $classBRequests = BorrowRequest::where('class_code_id', $this->classB)->pluck('id')->all();
        $leaked = DB::table('notifications')->where('user_id', $this->instA->id)->whereIn('borrow_request_id', $classBRequests)->count();
        $this->assertSame(0, $leaked, 'Instructor A got notifications about class B requests');
    }

    /**
     * BUG: InventoryReportsController::variance returns InventoryVariance::report()
     * unscoped, so an instructor sees every borrower's name (other classes'
     * students and walk-in guests) in the Over/Under lines. returnedItems in the
     * same controller is scoped; variance is not.
     */
    public function test_bug_inventory_variance_report_is_not_scoped_for_instructors(): void
    {
        $text = $this->bodyText($this->getJson('/api/reports/inventory-variance', $this->auth($this->instA))->assertStatus(200));
        $this->assertStringNotContainsString('Bravoone', $text, 'Class B student named in instructor A\'s variance report');
        $this->assertStringNotContainsString('Guest Bravowalker', $text, 'Class B walk-in borrower named in instructor A\'s variance report');
    }

    /**
     * BUG: walk-in stock movements store the borrower's name in the reason
     * ("Walk-in borrowing for <name>"), and /inventory/movements and
     * /inventory/activity-logs are not scoped, so instructor A sees who borrowed
     * class B's walk-ins although /walk-in-transactions hides them
     * (WalkInTransactionController::scopeForViewer).
     */
    public function test_bug_stock_history_names_walk_in_borrowers_of_other_classes(): void
    {
        foreach (['inventory/movements', 'inventory/activity-logs'] as $url) {
            $text = $this->bodyText($this->getJson('/api/' . $url, $this->auth($this->instA))->assertStatus(200));
            $this->assertStringNotContainsString('Guest Bravowalker', $text, "{$url} names a class B walk-in borrower to instructor A");
        }
    }

    /**
     * BUG (minor): reports/analytics and /summary scope the numbers to the
     * instructor's classes but build meta.filtersLabel from the raw student_id
     * filter, so any student id resolves to that student's name.
     */
    public function test_bug_analytics_filter_label_names_a_student_outside_the_instructors_classes(): void
    {
        foreach (['reports/analytics', 'reports/analytics/summary'] as $url) {
            $text = $this->bodyText($this->getJson("/api/{$url}?period=month&student_id={$this->stuB1->id}", $this->auth($this->instA))->assertStatus(200));
            $this->assertStringNotContainsString('Bravoone', $text, "{$url} names class B's student to instructor A");
        }
    }

    private function crash(string $label, string $role, $res): string
    {
        $e = $res->exception ?? null;
        $where = $e ? (class_basename($e) . ': ' . $e->getMessage() . ' @ ' . str_replace(base_path() . DIRECTORY_SEPARATOR, '', $e->getFile()) . ':' . $e->getLine()) : '';
        $body = substr($this->bodyText($res), 0, 300);
        $log = $this->logged ? ' | log: ' . implode(' || ', array_map(fn ($l) => substr($l, 0, 300), $this->logged)) : '';
        return "500 {$label} as {$role}: {$where} | body: {$body}{$log}";
    }

    private function printMatrix(array $matrix, array $problems, array $skipped, array $known = []): void
    {
        $cols = ['anon', 'student', 'instructor', 'custodian', 'admin', 'superadmin'];
        $w = max(array_map('strlen', array_keys($matrix))) + 1;
        $out = "\n" . str_pad('route', $w) . implode(' ', array_map(fn ($c) => str_pad(substr($c, 0, 5), 6), $cols)) . "\n";
        foreach ($matrix as $label => $row) {
            $out .= str_pad($label, $w) . implode(' ', array_map(fn ($c) => str_pad((string) ($row[$c] ?? ''), 6), $cols)) . "\n";
        }
        $out .= "\nSSE routes only checked signed-out: " . implode(', ', $skipped) . "\n";
        $out .= "\nKNOWN (covered by test_bug_* tests, " . count($known) . "):\n" . implode("\n", array_map(fn ($p) => substr($p, 0, 220), $known)) . "\n";
        $out .= "\nNEW PROBLEMS (" . count($problems) . "):\n" . implode("\n", $problems) . "\n";
        fwrite(STDERR, $out);
    }

    // ── list caps ────────────────────────────────────────────────────────────

    private function firstList(array $data): array
    {
        foreach ($data as $v) {
            if (is_array($v) && array_is_list($v)) {
                return $v;
            }
        }
        return [];
    }

    public function test_borrow_request_list_defaults_to_20(): void
    {
        for ($n = 0; $n < 25; $n++) {
            $this->dbRequest($this->stuA1, $this->classA, $this->instA, 'returned', "Filler {$n}", ['returned_at' => now()]);
        }
        $default = $this->decrypt($this->getJson('/api/borrow-requests', $this->auth($this->custodian))->assertStatus(200));
        $this->assertCount(20, $default['requests'], 'Default page is 20');
        $all = $this->decrypt($this->getJson('/api/borrow-requests?limit=1000', $this->auth($this->custodian))->assertStatus(200));
        $this->assertGreaterThanOrEqual(35, count($all['requests']), 'Request pages pass limit=1000 and get everything');
    }

    public function test_catalog_returns_at_most_200_items_per_read(): void
    {
        $rows = [];
        for ($n = 0; $n < 210; $n++) {
            $rows[] = ['name' => "Filler Item {$n}", 'category' => 'Bakeware', 'tools_or_equipment' => 'Tools', 'quantity' => 1,
                'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('inventory_items')->insert($rows);
        foreach (['', '?limit=500', '?limit=1000&page=1'] as $q) {
            $data = $this->decrypt($this->getJson('/api/inventory/catalog' . $q, $this->auth($this->stuA1))->assertStatus(200));
            $items = $data['items'] ?? $this->firstList($data);
            $this->assertLessThanOrEqual(200, count($items), "Catalog{$q} returns at most 200");
            $this->assertNotEmpty($items);
        }
    }
}

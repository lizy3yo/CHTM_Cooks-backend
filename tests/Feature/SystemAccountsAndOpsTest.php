<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\ClassCode;
use App\Models\Notification;
use App\Models\ReplacementObligation;
use App\Models\User;
use App\Services\UserSessions;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Every non-inventory write, per role: accounts, classes, imports, profile,
 * settings, sessions, support, notifications, cart, the request steps, the
 * replacement cases and walk-ins. Each change is read back through the API.
 *
 * Tests marked "BUG:" fail on purpose: they show behaviour that should change.
 * Tests marked "ROLE RULE:" pass and pin down what the code does today where
 * it differs from "admin can do everything except superadmin-only actions".
 */
class SystemAccountsAndOpsTest extends TestCase
{
    use RefreshDatabase;

    private User $superadmin;
    private User $admin;
    private User $custodian;
    private User $instructor;      // teaches class A
    private User $otherInstructor; // teaches class B
    private User $studentA;        // class A
    private User $studentB;        // class A
    private User $studentC;        // class B
    private int $classA;
    private int $classB;
    private int $itemId;
    private string $day;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        // Nothing leaves the machine (AI, Cloudinary).
        Http::fake();

        $this->superadmin = $this->user('superadmin');
        $this->admin = $this->user('admin');
        $this->custodian = $this->user('custodian');
        $this->instructor = $this->user('instructor');
        $this->otherInstructor = $this->user('instructor');
        $this->studentA = $this->user('student');
        $this->studentB = $this->user('student');
        $this->studentC = $this->user('student');

        $this->classA = $this->classCode('CK-101', 'CK101', $this->instructor);
        $this->classB = $this->classCode('CK-201', 'CK201', $this->otherInstructor);
        DB::table('class_code_student')->insert([
            ['class_code_id' => $this->classA, 'user_id' => $this->studentA->id],
            ['class_code_id' => $this->classA, 'user_id' => $this->studentB->id],
            ['class_code_id' => $this->classB, 'user_id' => $this->studentC->id],
        ]);

        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Sheet Pan', 'category' => 'Bakeware', 'tools_or_equipment' => 'Equipment',
            'quantity' => 10, 'unit_price' => 250, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->day = Carbon::today('Asia/Manila')->addDays(2)->toDateString();
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function user(string $role, array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $attrs));
    }

    private function classCode(string $code, string $course, ?User $instructor): int
    {
        $id = DB::table('class_codes')->insertGetId([
            'code' => $code, 'course_code' => $course, 'course_name' => 'Kitchen ' . $code,
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($instructor) {
            DB::table('class_code_instructor')->insert(['class_code_id' => $id, 'user_id' => $instructor->id]);
        }
        return $id;
    }

    private function token(User $user, array $claims = []): string
    {
        $secret = env('JWT_SECRET', 'test-secret-key-that-is-long-enough-for-jwt');
        return JwtHelper::sign(array_merge(['userId' => $user->id], $claims), $secret);
    }

    private function auth(User $user, array $claims = []): array
    {
        return ['Authorization' => 'Bearer ' . $this->token($user, $claims)];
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

    private function sendWithHeaders(string $method, string $uri, array $body, array $headers)
    {
        $this->freshControllers();
        return $this->json($method, $uri, $this->encrypt($body), $headers);
    }

    /** The test app keeps controller instances between calls; real requests don't. */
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

    private function read(string $uri, User $as): array
    {
        return $this->decrypt($this->getJson($uri, $this->auth($as))->assertStatus(200));
    }

    /** A request straight in the database, in any status. */
    private function request(User $student, int $classId, string $status, int $qty = 1, array $extra = []): BorrowRequest
    {
        $instructorId = DB::table('class_code_instructor')->where('class_code_id', $classId)->value('user_id');
        $req = BorrowRequest::create(array_merge([
            'student_id' => $student->id,
            'instructor_id' => $instructorId,
            'class_code_id' => $classId,
            'purpose' => 'Practical exam',
            'borrow_date' => Carbon::parse($this->day . ' 08:00', 'Asia/Manila'),
            'return_date' => Carbon::parse($this->day . ' 17:00', 'Asia/Manila'),
            'status' => $status,
            'created_by' => $student->id,
        ], $extra));
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->itemId,
            'name' => 'Sheet Pan', 'quantity' => $qty, 'category' => 'Bakeware',
        ]);
        return $req;
    }

    private function createRequestBody(int $classId, ?string $day = null): array
    {
        $day ??= $this->day;
        return [
            'classCodeId' => $classId,
            'purpose' => 'Practical exam',
            'borrowDate' => $day . 'T08:00:00+08:00',
            'returnDate' => $day . 'T17:00:00+08:00',
            'items' => [['itemId' => $this->itemId, 'quantity' => 1]],
        ];
    }

    /** A replacement case on a class A request: 1 sheet pan damaged. */
    private function openCase(?int $classId = null): ReplacementObligation
    {
        $req = $this->request($this->studentA, $classId ?? $this->classA, 'borrowed', 2);
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", [
            'items' => [['itemId' => $this->itemId, 'status' => 'damaged', 'damagedQuantity' => 1, 'missingQuantity' => 0]],
        ], $this->custodian)->assertStatus(200);
        return ReplacementObligation::where('borrow_request_id', $req->id)->firstOrFail();
    }

    private function newUserBody(array $over = []): array
    {
        return array_merge([
            'email' => 'new.person@example.test',
            'password' => 'Strong-Pass-123!',
            'role' => 'student',
            'firstName' => 'New',
            'lastName' => 'Person',
            'yearLevel' => '2nd Year',
            'block' => 'B',
        ], $over);
    }

    private function newClassBody(array $over = []): array
    {
        return array_merge([
            'courseCode' => 'HM-305', 'courseName' => 'Pastry Arts', 'section' => 'C',
            'academicYear' => '2026-2027', 'semester' => 'Second', 'maxEnrollment' => 30,
        ], $over);
    }

    // ── user accounts ───────────────────────────────────────────────────────

    public function test_superadmin_creates_a_user_and_reads_it_back(): void
    {
        $res = $this->send('POST', '/api/users', $this->newUserBody(['email' => 'New.Person@Example.test']), $this->superadmin)->assertStatus(201);
        $id = $this->decrypt($res)['user']['id'];

        $user = $this->read("/api/users/{$id}", $this->superadmin)['user'];
        $this->assertSame('new.person@example.test', $user['email']);
        $this->assertSame(['student', 'New', 'Person', '2nd Year', 'B', true, true],
            [$user['role'], $user['firstName'], $user['lastName'], $user['yearLevel'], $user['block'], $user['isActive'], $user['mustChangePassword']]);

        // Admin reads it too (admin sees everyone).
        $this->assertSame($id, $this->read("/api/users/{$id}", $this->admin)['user']['id']);
    }

    public function test_only_superadmin_may_create_update_or_delete_users(): void
    {
        // ROLE RULE: routes/api.php:191-196 keeps account management superadmin-only;
        // admin is refused too (deliberate, per the route comment).
        $target = $this->user('student');
        foreach ([$this->admin, $this->custodian, $this->instructor, $this->studentA] as $as) {
            $this->send('POST', '/api/users', $this->newUserBody(['email' => "x{$as->id}@example.test"]), $as)->assertStatus(403);
            $this->send('PATCH', "/api/users?userId={$target->id}", ['firstName' => 'Hacked'], $as)->assertStatus(403);
            $this->send('DELETE', "/api/users?userId={$target->id}", [], $as)->assertStatus(403);
        }
        $this->assertSame(0, User::where('email', 'like', 'x%@example.test')->count());
        $this->assertNotSame('Hacked', $target->fresh()->first_name);
        $this->assertNotNull($target->fresh());
    }

    public function test_user_create_validation_errors_are_400_not_500(): void
    {
        $this->send('POST', '/api/users', $this->newUserBody(['email' => $this->studentA->email]), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/users', $this->newUserBody(['role' => 'janitor']), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/users', $this->newUserBody(['password' => 'weakpass']), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/users', $this->newUserBody(['firstName' => '']), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/users', $this->newUserBody(['email' => 'not-an-email']), $this->superadmin)->assertStatus(400);
        $this->assertSame(0, User::where('first_name', 'New')->count());
    }

    public function test_superadmin_updates_a_user_and_the_change_is_visible(): void
    {
        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", [
            'firstName' => 'Maria', 'lastName' => 'Santos', 'middleName' => 'Reyes',
            'studentNumber' => '2026-0001', 'program' => 'BSHM', 'enrollmentStatus' => 'For Enlistment',
            'yearLevel' => '3rd Year', 'block' => 'C',
        ], $this->superadmin)->assertStatus(200);

        $user = $this->read("/api/users/{$this->studentA->id}", $this->superadmin)['user'];
        $this->assertSame(['Maria', 'Santos', 'Reyes', '2026-0001', 'BSHM', 'For Enlistment', '3rd Year', 'C'],
            [$user['firstName'], $user['lastName'], $user['middleName'], $user['studentNumber'], $user['program'], $user['enrollmentStatus'], $user['yearLevel'], $user['block']]);

        // Role change.
        $this->send('PATCH', "/api/users?userId={$this->custodian->id}", ['role' => 'admin'], $this->superadmin)->assertStatus(200);
        $this->assertSame('admin', $this->read("/api/users/{$this->custodian->id}", $this->superadmin)['user']['role']);
    }

    public function test_user_update_validation_errors_are_4xx(): void
    {
        $this->send('PATCH', '/api/users', ['firstName' => 'X'], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', '/api/users?userId=999999', ['firstName' => 'X'], $this->superadmin)->assertStatus(404);
        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['program' => 'BSIT'], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['role' => 'janitor'], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['enrollmentStatus' => 'Maybe'], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['studentNumber' => '2026-0009'], $this->superadmin)->assertStatus(200);
        // Another student cannot take the same student number.
        $this->send('PATCH', "/api/users?userId={$this->studentB->id}", ['studentNumber' => '2026-0009'], $this->superadmin)->assertStatus(400);
    }

    public function test_deactivating_a_user_locks_out_their_existing_token(): void
    {
        $headers = $this->auth($this->studentA);
        $this->getJson('/api/auth/profile', $headers)->assertStatus(200);

        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['isActive' => false], $this->superadmin)->assertStatus(200);
        $this->assertFalse($this->read("/api/users/{$this->studentA->id}", $this->superadmin)['user']['isActive']);
        $this->getJson('/api/auth/profile', $headers)->assertStatus(401);
    }

    public function test_dropping_a_students_enrollment_status_stops_new_requests(): void
    {
        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['enrollmentStatus' => 'Dropped'], $this->superadmin)->assertStatus(200);
        $res = $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA), $this->studentA)->assertStatus(403);
        $this->assertSame('NOT_ENROLLED', $this->decrypt($res)['code']);

        $this->send('PATCH', "/api/users?userId={$this->studentA->id}", ['enrollmentStatus' => 'Officially Enrolled'], $this->superadmin)->assertStatus(200);
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA), $this->studentA)->assertStatus(201);
    }

    public function test_deleting_a_user_with_no_records_removes_them(): void
    {
        $temp = $this->user('student');
        $this->send('DELETE', "/api/users?userId={$temp->id}", [], $this->superadmin)->assertStatus(200);
        $this->getJson("/api/users/{$temp->id}", $this->auth($this->superadmin))->assertStatus(404);
        $this->send('DELETE', "/api/users?userId={$temp->id}", [], $this->superadmin)->assertStatus(404);
        $this->send('DELETE', '/api/users', [], $this->superadmin)->assertStatus(400);
    }

    public function test_deleting_a_student_with_requests_keeps_their_borrowing_history(): void
    {
        // BUG: UserController::delete (app/Http/Controllers/UserController.php:253) hard-deletes the
        // user, and borrow_requests.student_id / replacement_obligations.student_id cascade on delete
        // (migrations 2026_06_05_151042:11, 2026_06_05_151046_create_replacement_obligations_table:12).
        // Requests, items still out on loan and replacement debts vanish. Deleting should be refused
        // (or the account deactivated) while the user has records.
        $req = $this->request($this->studentA, $this->classA, 'borrowed', 2);
        $res = $this->send('DELETE', "/api/users?userId={$this->studentA->id}", [], $this->superadmin);

        $refused = $res->status() >= 400 && $res->status() < 500;
        $this->assertTrue($refused || BorrowRequest::whereKey($req->id)->exists(),
            "Deleting the student returned {$res->status()} and their borrowed request #{$req->id} was deleted with them.");
    }

    public function test_deleting_a_staff_account_does_not_delete_inventory_items_they_created(): void
    {
        // BUG: inventory_items.created_by cascades on delete (migration 2026_06_05_151040_create_inventory_tables:16),
        // so deleting the custodian who added an item deletes the item itself (and, through
        // borrow_request_items.item_id, the lines of every request for it). UserController::delete:253.
        $keeper = $this->user('custodian');
        $item = DB::table('inventory_items')->insertGetId([
            'name' => 'Stock Pot', 'category' => 'Cookware', 'tools_or_equipment' => 'Equipment',
            'quantity' => 4, 'created_by' => $keeper->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $res = $this->send('DELETE', "/api/users?userId={$keeper->id}", [], $this->superadmin);

        $refused = $res->status() >= 400 && $res->status() < 500;
        $this->assertTrue($refused || DB::table('inventory_items')->where('id', $item)->exists(),
            "Deleting the custodian returned {$res->status()} and the Stock Pot they created was deleted.");
    }

    public function test_superadmin_cannot_delete_their_own_account(): void
    {
        // BUG: UserController::delete (UserController.php:241-260) has no self check, unlike
        // SecurityAuditController::revokeSessions which refuses your own account. The only
        // superadmin can delete themselves (or deactivate/demote themselves via PATCH /users)
        // and lock everyone out of account management.
        $res = $this->send('DELETE', "/api/users?userId={$this->superadmin->id}", [], $this->superadmin);
        $this->assertTrue($res->status() >= 400 && $res->status() < 500, "Self-delete returned {$res->status()}");
        $this->assertNotNull($this->superadmin->fresh());
    }

    // ── imports ─────────────────────────────────────────────────────────────

    public function test_imported_accounts_must_change_the_temporary_password(): void
    {
        // BUG: DataImportController::users (DataImportController.php:152-162) creates the accounts
        // without must_change_password, so every imported account keeps the shared temporary
        // password with no forced change. UserController::create sets it (UserController.php:185).
        $this->send('POST', '/api/users/import', [
            'role' => 'instructor', 'temporaryPassword' => 'Temp-Pass-123',
            'rows' => [['firstName' => 'Ana', 'lastName' => 'Lopez', 'email' => 'ana.import@example.test']],
        ], $this->superadmin)->assertStatus(200);

        $ana = User::where('email', 'ana.import@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('Temp-Pass-123', $ana->password));
        $this->assertTrue((bool) $ana->must_change_password, 'An imported account should have to change its temporary password.');
    }

    public function test_class_import_is_superadmin_only_and_validates(): void
    {
        $row = ['courseCode' => 'HM-401', 'courseName' => 'Garde Manger', 'section' => 'A', 'academicYear' => '2026-2027', 'semester' => 'First'];
        foreach ([$this->admin, $this->custodian, $this->instructor, $this->studentA] as $as) {
            $this->send('POST', '/api/class-codes/import', ['rows' => [$row]], $as)->assertStatus(403);
        }
        $this->assertSame(0, ClassCode::where('course_code', 'HM-401')->count());

        $this->send('POST', '/api/class-codes/import', ['rows' => []], $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/class-codes/import', ['rows' => [array_merge($row, ['semester' => 'Winter'])]], $this->superadmin)->assertStatus(422);
        $this->send('POST', '/api/users/import', ['role' => 'admin', 'temporaryPassword' => 'Temp-Pass-123', 'rows' => [['email' => 'a@b.test']]], $this->superadmin)->assertStatus(400);

        $this->send('POST', '/api/class-codes/import', ['rows' => [$row]], $this->superadmin)->assertStatus(200);
        $classes = $this->read('/api/class-codes?search=HM-401', $this->admin)['classCodes'];
        $this->assertSame(['Garde Manger'], array_column($classes, 'courseName'));
    }

    // ── class codes ─────────────────────────────────────────────────────────

    public function test_superadmin_creates_a_class_and_reads_it_back(): void
    {
        $res = $this->send('POST', '/api/class-codes', $this->newClassBody(['instructorIds' => [$this->otherInstructor->id]]), $this->superadmin)->assertStatus(201);
        $created = $this->decrypt($res)['classCode'];
        $this->assertMatchesRegularExpression('/^[A-Z0-9]{6}$/', $created['code']);

        $class = $this->read("/api/class-codes/{$created['id']}?populate=true", $this->superadmin)['classCode'];
        $this->assertSame(['HM-305', 'Pastry Arts', 'C', '2026-2027', 'Second', 30],
            [$class['courseCode'], $class['courseName'], $class['section'], $class['academicYear'], $class['semester'], $class['maxEnrollment']]);
        $this->assertSame([(string) $this->otherInstructor->id], array_column($class['instructors'], 'id'));

        // The assigned instructor now has it among their classes.
        $mine = array_column($this->read('/api/class-codes/my-classes', $this->otherInstructor)['classCodes'], 'id');
        $this->assertContains($created['id'], $mine);
    }

    public function test_only_superadmin_may_change_classes_or_enrolments(): void
    {
        // ROLE RULE: routes/api.php:191-202 keeps class management superadmin-only; admin is refused.
        foreach ([$this->admin, $this->custodian, $this->instructor, $this->studentA] as $as) {
            $this->send('POST', '/api/class-codes', $this->newClassBody(), $as)->assertStatus(403);
            $this->send('PATCH', "/api/class-codes/{$this->classA}", ['courseName' => 'Renamed'], $as)->assertStatus(403);
            $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->studentC->id]], $as)->assertStatus(403);
            $this->send('DELETE', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->studentA->id]], $as)->assertStatus(403);
            $this->send('DELETE', "/api/class-codes/{$this->classA}", [], $as)->assertStatus(403);
        }
        $this->assertSame(0, ClassCode::where('course_code', 'HM-305')->count());
        $this->assertSame('Kitchen CK-101', ClassCode::find($this->classA)->course_name);
        $this->assertSame(2, DB::table('class_code_student')->where('class_code_id', $this->classA)->count());
    }

    public function test_class_validation_errors_are_4xx_not_500(): void
    {
        $this->send('POST', '/api/class-codes', $this->newClassBody(['semester' => 'Winter']), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/class-codes', $this->newClassBody(['maxEnrollment' => 0]), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/class-codes', $this->newClassBody(['instructorIds' => [999999]]), $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/class-codes', $this->newClassBody(['courseCode' => '']), $this->superadmin)->assertStatus(400);
        $this->send('PATCH', '/api/class-codes/999999', ['courseName' => 'X'], $this->superadmin)->assertStatus(404);
        $this->send('PATCH', "/api/class-codes/{$this->classA}", ['maxEnrollment' => 0], $this->superadmin)->assertStatus(400);
        $this->send('DELETE', '/api/class-codes/999999', [], $this->superadmin)->assertStatus(404);
        $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [999999]], $this->superadmin)->assertStatus(400);
        $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", [], $this->superadmin)->assertStatus(400);
        $this->send('POST', '/api/class-codes/999999/enrollments', ['studentIds' => [$this->studentC->id]], $this->superadmin)->assertStatus(404);
        $this->assertSame(0, ClassCode::where('course_code', 'HM-305')->count());
    }

    public function test_superadmin_updates_a_class_and_reassigns_instructors(): void
    {
        $req = $this->request($this->studentA, $this->classA, 'pending_instructor', 1, ['instructor_id' => null]);

        $this->send('PATCH', "/api/class-codes/{$this->classA}", [
            'courseName' => 'Kitchen Essentials', 'maxEnrollment' => 25, 'semester' => 'Second',
            'isArchived' => true, 'instructorIds' => [$this->otherInstructor->id],
        ], $this->superadmin)->assertStatus(200);

        $class = $this->read("/api/class-codes/{$this->classA}?populate=true", $this->superadmin)['classCode'];
        $this->assertSame(['Kitchen Essentials', 25, 'Second', true], [$class['courseName'], $class['maxEnrollment'], $class['semester'], $class['isArchived']]);
        $this->assertSame([(string) $this->otherInstructor->id], array_column($class['instructors'], 'id'));

        // The old instructor no longer reviews the class's requests; the new one does.
        $this->getJson("/api/borrow-requests/{$req->id}", $this->auth($this->instructor))->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$req->id}/approve", [], $this->instructor)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$req->id}/approve", [], $this->otherInstructor)->assertStatus(200);
    }

    public function test_enrolling_a_student_shows_them_in_the_class_and_lets_them_request(): void
    {
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA), $this->studentC)->assertStatus(403);

        $res = $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->studentC->id]], $this->superadmin)->assertStatus(200);
        $this->assertSame(3, $this->decrypt($res)['studentCount']);

        $students = array_column($this->read("/api/class-codes/{$this->classA}?populate=true", $this->superadmin)['classCode']['students'], 'id');
        $this->assertContains((string) $this->studentC->id, $students);
        // Their instructor now sees them in the directory.
        $this->getJson("/api/users/{$this->studentC->id}", $this->auth($this->instructor))->assertStatus(200);

        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA), $this->studentC)->assertStatus(201);
    }

    public function test_enrolling_an_already_enrolled_student_changes_nothing(): void
    {
        $res = $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->studentA->id, $this->studentA->id]], $this->superadmin)->assertStatus(200);
        $this->assertSame(2, $this->decrypt($res)['studentCount']);
        $this->assertSame(1, DB::table('class_code_student')->where('class_code_id', $this->classA)->where('user_id', $this->studentA->id)->count());
    }

    public function test_unenrolling_a_student_removes_them_and_blocks_new_requests(): void
    {
        $res = $this->send('DELETE', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->studentB->id]], $this->superadmin)->assertStatus(200);
        $this->assertSame(1, $this->decrypt($res)['studentCount']);

        $students = array_column($this->read("/api/class-codes/{$this->classA}?populate=true", $this->superadmin)['classCode']['students'], 'id');
        $this->assertSame([(string) $this->studentA->id], $students);
        $this->getJson("/api/users/{$this->studentB->id}", $this->auth($this->instructor))->assertStatus(404);
        $res = $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA), $this->studentB)->assertStatus(403);
        $this->assertSame('NOT_IN_CLASS', $this->decrypt($res)['code']);
    }

    public function test_a_class_cannot_be_created_twice_for_the_same_course_section_and_term(): void
    {
        // BUG: ClassCodeController::create (ClassCodeController.php:208-250) only makes the random
        // code unique; the same course + section + year + semester can be created again. The roster
        // import treats that combination as one class (DataImportController.php:252-256) and findClass (:57) picks
        // the newest when enrolling, so students land in only one of the copies.
        $this->send('POST', '/api/class-codes', $this->newClassBody(), $this->superadmin)->assertStatus(201);
        $second = $this->send('POST', '/api/class-codes', $this->newClassBody(), $this->superadmin);

        $this->assertSame(1, ClassCode::where('course_code', 'HM-305')->where('section', 'C')->count(),
            "A second identical class was accepted ({$second->status()}).");
    }

    public function test_deleting_a_class_with_requests_keeps_the_requests(): void
    {
        // BUG: ClassCodeController::delete (ClassCodeController.php:293-306) hard-deletes the class and
        // borrow_requests.class_code_id cascades (migration 2026_06_05_151042:14): every request of the
        // class, including items still out on loan, is erased. Should be refused (or archived) while
        // the class has requests or students.
        $req = $this->request($this->studentA, $this->classA, 'borrowed', 3);
        $res = $this->send('DELETE', "/api/class-codes/{$this->classA}", [], $this->superadmin);

        $refused = $res->status() >= 400 && $res->status() < 500;
        $this->assertTrue($refused || BorrowRequest::whereKey($req->id)->exists(),
            "Deleting the class returned {$res->status()} and its borrowed request #{$req->id} was deleted.");
    }

    public function test_deleting_an_empty_class_removes_it(): void
    {
        $id = $this->classCode('CK-999', 'CK999', null);
        $this->send('DELETE', "/api/class-codes/{$id}", [], $this->superadmin)->assertStatus(200);
        $this->getJson("/api/class-codes/{$id}", $this->auth($this->superadmin))->assertStatus(404);
    }

    public function test_only_students_can_be_enrolled_in_a_class(): void
    {
        // BUG: enrollStudents validates studentIds.* only with exists:users,id
        // (ClassCodeController.php:317), so instructors, custodians or admins can be put on a class
        // roster as students. Same for instructorIds on create/update (lines 218, 265): any user id.
        $res = $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->custodian->id]], $this->superadmin);
        $this->assertFalse(DB::table('class_code_student')->where('user_id', $this->custodian->id)->exists(),
            "A custodian was enrolled as a student ({$res->status()}).");
    }

    public function test_enrolment_respects_the_class_maximum(): void
    {
        // BUG: max_enrollment is stored and shown but never enforced (ClassCodeController.php:308-327).
        DB::table('class_codes')->where('id', $this->classA)->update(['max_enrollment' => 2]);
        $res = $this->send('POST', "/api/class-codes/{$this->classA}/enrollments", ['studentIds' => [$this->studentC->id]], $this->superadmin);
        $this->assertSame(2, DB::table('class_code_student')->where('class_code_id', $this->classA)->count(),
            "A full class (max 2) took a third student ({$res->status()}).");
    }

    // ── profile, password, onboarding ───────────────────────────────────────

    public function test_profile_update_is_saved_and_cannot_change_role(): void
    {
        foreach ([$this->studentA, $this->instructor, $this->custodian, $this->admin, $this->superadmin] as $u) {
            $this->send('PATCH', '/api/auth/profile', [
                'firstName' => 'Jo', 'lastName' => 'Cruz', 'yearLevel' => '1st Year', 'block' => 'D',
                'role' => 'superadmin', 'isActive' => false, 'email' => 'taken@example.test',
            ], $u)->assertStatus(200);

            $me = $this->read('/api/auth/profile', $u)['user'];
            $this->assertSame(['Jo', 'Cruz', '1st Year', 'D', $u->role, true, $u->email],
                [$me['firstName'], $me['lastName'], $me['yearLevel'], $me['block'], $me['role'], $me['isActive'], $me['email']]);
        }
    }

    public function test_profile_update_validation_is_400(): void
    {
        $this->send('PATCH', '/api/auth/profile', ['firstName' => 'Jo'], $this->studentA)->assertStatus(400);
        $this->send('PATCH', '/api/auth/profile', ['firstName' => str_repeat('a', 101), 'lastName' => 'Cruz'], $this->studentA)->assertStatus(400);
        $this->assertNotSame('Jo', $this->studentA->fresh()->first_name);
    }

    public function test_password_change_needs_the_current_password_and_a_strong_new_one(): void
    {
        $this->send('PATCH', '/api/auth/profile/password', ['currentPassword' => 'wrong', 'newPassword' => 'New-Strong-Pass-1!'], $this->studentA)->assertStatus(400);
        $this->send('PATCH', '/api/auth/profile/password', ['currentPassword' => 'password', 'newPassword' => 'weak'], $this->studentA)->assertStatus(400);
        $this->send('PATCH', '/api/auth/profile/password', ['currentPassword' => 'password'], $this->studentA)->assertStatus(400);
        $this->assertTrue(Hash::check('password', $this->studentA->fresh()->password));

        $this->send('PATCH', '/api/auth/profile/password', ['currentPassword' => 'password', 'newPassword' => 'New-Strong-Pass-1!'], $this->studentA)->assertStatus(200);
        $this->assertTrue(Hash::check('New-Strong-Pass-1!', $this->studentA->fresh()->password));
    }

    public function test_onboarding_complete_and_reset_show_on_me(): void
    {
        $this->assertNull($this->read('/api/auth/me', $this->instructor)['user']['onboardingCompletedAt']);
        $this->send('POST', '/api/auth/onboarding/complete', [], $this->instructor)->assertStatus(200);
        $this->assertNotNull($this->read('/api/auth/me', $this->instructor)['user']['onboardingCompletedAt']);
        $this->send('DELETE', '/api/auth/onboarding/complete', [], $this->instructor)->assertStatus(200);
        $this->assertNull($this->read('/api/auth/me', $this->instructor)['user']['onboardingCompletedAt']);
    }

    // ── borrowing and security settings ─────────────────────────────────────

    public function test_borrow_settings_are_changed_by_custodian_admin_and_superadmin_only(): void
    {
        foreach ([$this->instructor, $this->studentA] as $as) {
            $this->send('PATCH', '/api/borrow-settings', ['maxStandardDays' => 3], $as)->assertStatus(403);
        }
        $this->assertSame(30, $this->read('/api/borrow-settings', $this->studentA)['maxStandardDays']);

        foreach ([[$this->custodian, 10], [$this->admin, 11], [$this->superadmin, 12]] as [$as, $days]) {
            $res = $this->send('PATCH', '/api/borrow-settings', ['maxStandardDays' => $days], $as)->assertStatus(200);
            $this->assertSame($days, $this->decrypt($res)['settings']['maxStandardDays']);
            // Everyone signed in reads the new value.
            $this->assertSame($days, $this->read('/api/borrow-settings', $this->studentA)['maxStandardDays']);
        }
    }

    public function test_borrow_settings_validation_is_400(): void
    {
        $this->send('PATCH', '/api/borrow-settings', ['maxAdvanceDays' => -1], $this->custodian)->assertStatus(400);
        $this->send('PATCH', '/api/borrow-settings', ['maxStandardDays' => 'lots'], $this->custodian)->assertStatus(400);
        $this->send('PATCH', '/api/borrow-settings', ['allowedExtendedReasons' => 'one'], $this->custodian)->assertStatus(400);
        $this->assertSame(7, $this->read('/api/borrow-settings', $this->custodian)['maxAdvanceDays']);
    }

    public function test_changing_max_advance_days_changes_the_booking_window(): void
    {
        $today = Carbon::today('Asia/Manila');
        $in5 = $today->copy()->addDays(5)->toDateString();
        $in9 = $today->copy()->addDays(9)->toDateString();

        // Default 7: day 9 refused.
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA, $in9), $this->studentA)->assertStatus(400);

        $this->send('PATCH', '/api/borrow-settings', ['maxAdvanceDays' => 10], $this->admin)->assertStatus(200);
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA, $in9), $this->studentA)->assertStatus(201);

        $this->send('PATCH', '/api/borrow-settings', ['maxAdvanceDays' => 3], $this->custodian)->assertStatus(200);
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA, $in5), $this->studentB)->assertStatus(400);
        // The earliest day still stays the day after tomorrow.
        $tomorrow = $today->copy()->addDay()->toDateString();
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA, $tomorrow), $this->studentB)->assertStatus(400);
        $this->send('POST', '/api/borrow-requests', $this->createRequestBody($this->classA, $this->day), $this->studentB)->assertStatus(201);
    }

    public function test_security_settings_are_superadmin_only_and_take_effect(): void
    {
        foreach ([$this->admin, $this->custodian, $this->instructor, $this->studentA] as $as) {
            // ROLE RULE: /security/* is superadmin-only (routes/api.php:256-267); admin refused.
            $this->send('PUT', '/api/security/settings', ['sessionTimeoutMinutes' => 60], $as)->assertStatus(403);
        }
        $this->send('PUT', '/api/security/settings', ['sessionTimeoutMinutes' => 2], $this->superadmin)->assertStatus(400);
        $this->send('PUT', '/api/security/settings', ['blockedIPs' => ['not-an-ip']], $this->superadmin)->assertStatus(400);
        $this->send('PUT', '/api/security/settings', ['require2FA' => 'sometimes'], $this->superadmin)->assertStatus(400);

        $this->send('PUT', '/api/security/settings', ['sessionTimeoutMinutes' => 45, 'require2FA' => true], $this->superadmin)->assertStatus(200);
        $settings = $this->read('/api/security/settings', $this->superadmin);
        $this->assertSame([45, true], [$settings['sessionTimeoutMinutes'], $settings['require2FA']]);
        $this->assertSame(45, $this->read('/api/security/sessions', $this->superadmin)['idleTimeoutMinutes']);
        $this->assertSame(45, $this->read('/api/auth/me', $this->studentA)['user']['sessionIdleTimeoutMinutes']);
    }

    public function test_blocking_an_ip_refuses_it_but_never_your_own(): void
    {
        $this->send('PUT', '/api/security/settings', ['blockedIPs' => ['127.0.0.0/24']], $this->superadmin)->assertStatus(422);

        $this->send('PUT', '/api/security/settings', ['blockedIPs' => ['10.9.9.0/24']], $this->superadmin)->assertStatus(200);
        $this->getJson('/api/auth/profile', $this->auth($this->studentA))->assertStatus(200);

        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
        $res = $this->getJson('/api/auth/profile', $this->auth($this->studentA))->assertStatus(403);
        $this->assertSame('IP_BLOCKED', $this->decrypt($res)['code']);
        $this->withServerVariables([]);
    }

    public function test_revoking_sessions_signs_the_user_out_everywhere(): void
    {
        $sid = UserSessions::start($this->studentA, request(), false);
        $withSession = $this->auth($this->studentA, ['sid' => $sid]);
        $legacy = $this->auth($this->studentA);
        $this->getJson('/api/auth/profile', $withSession)->assertStatus(200);

        foreach ([$this->admin, $this->custodian, $this->instructor, $this->studentB] as $as) {
            $this->send('POST', "/api/security/sessions/{$this->studentA->id}/revoke", [], $as)->assertStatus(403);
        }
        $this->getJson('/api/auth/profile', $withSession)->assertStatus(200);

        $this->send('POST', '/api/security/sessions/999999/revoke', [], $this->superadmin)->assertStatus(404);
        $this->send('POST', "/api/security/sessions/{$this->superadmin->id}/revoke", [], $this->superadmin)->assertStatus(422);
        $this->send('POST', "/api/security/sessions/{$this->studentA->id}/revoke", [], $this->superadmin)->assertStatus(200);

        foreach ([$withSession, $legacy] as $headers) {
            $res = $this->getJson('/api/auth/profile', $headers)->assertStatus(401);
            $this->assertSame('SESSION_REVOKED', $this->decrypt($res)['code']);
        }
        $this->assertNotNull(DB::table('user_sessions')->where('id', $sid)->value('revoked_at'));
        // Others are not affected.
        $this->getJson('/api/auth/profile', $this->auth($this->studentB))->assertStatus(200);
    }

    public function test_failed_logins_can_be_cleared_by_superadmin_only(): void
    {
        DB::table('failed_login_attempts')->insert([
            'ip' => '10.0.0.7', 'email' => 'someone@example.test', 'reason' => 'bad_password', 'risk' => 'low', 'occurred_at' => now(),
        ]);
        foreach ([$this->admin, $this->custodian, $this->studentA] as $as) {
            $this->send('DELETE', '/api/security/failed-logins', [], $as)->assertStatus(403);
        }
        $this->assertCount(1, $this->read('/api/security/failed-logins', $this->superadmin)['failedLogins']);
        $this->send('DELETE', '/api/security/failed-logins', [], $this->superadmin)->assertStatus(200);
        $this->assertCount(0, $this->read('/api/security/failed-logins', $this->superadmin)['failedLogins']);
    }

    public function test_security_audit_run_is_superadmin_only_and_saved(): void
    {
        $this->send('POST', '/api/security/audit', [], $this->admin)->assertStatus(403);
        $this->assertNull($this->read('/api/security/audit', $this->superadmin)['report']);

        $report = $this->decrypt($this->send('POST', '/api/security/audit', [], $this->superadmin)->assertStatus(200))['report'];
        $this->assertContains($report['riskLevel'], ['low', 'medium', 'high']);
        $this->assertSame($report['ranAt'], $this->read('/api/security/audit', $this->superadmin)['report']['ranAt']);
    }

    // ── request steps: who may do them ──────────────────────────────────────

    public function test_instructor_cannot_view_approve_or_decline_another_classes_request(): void
    {
        $theirs = $this->request($this->studentC, $this->classB, 'pending_instructor');

        $this->getJson("/api/borrow-requests/{$theirs->id}", $this->auth($this->instructor))->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$theirs->id}/approve", [], $this->instructor)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$theirs->id}/reject", ['reason' => 'Not mine'], $this->instructor)->assertStatus(403);
        $this->assertSame('pending_instructor', $theirs->fresh()->status);

        $ids = array_column($this->read('/api/borrow-requests?limit=100', $this->instructor)['requests'], 'id');
        $this->assertNotContains((string) $theirs->id, $ids);
        $this->getJson("/api/users/{$this->studentC->id}", $this->auth($this->instructor))->assertStatus(404);

        // Their own instructor can.
        $this->send('POST', "/api/borrow-requests/{$theirs->id}/approve", [], $this->otherInstructor)->assertStatus(200);
        $this->assertSame('approved_instructor', $theirs->fresh()->status);
    }

    public function test_reject_needs_a_reason_and_is_saved(): void
    {
        $req = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $this->send('POST', "/api/borrow-requests/{$req->id}/reject", [], $this->instructor)->assertStatus(400);
        $this->send('POST', "/api/borrow-requests/{$req->id}/reject", ['reason' => 'Wrong class', 'notes' => 'Use CK-201'], $this->instructor)->assertStatus(200);

        $read = $this->read("/api/borrow-requests/{$req->id}", $this->studentA);
        $this->assertSame('rejected', $read['status']);
        $this->assertSame('rejected', $req->fresh()->status);
        $this->assertSame('Wrong class', $req->fresh()->reject_reason);
    }

    public function test_superadmin_may_approve_decline_and_cancel_any_request(): void
    {
        $a = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $this->send('POST', "/api/borrow-requests/{$a->id}/approve", [], $this->superadmin)->assertStatus(200);
        $this->assertSame('approved_instructor', $this->read("/api/borrow-requests/{$a->id}", $this->studentA)['status']);
        $this->send('DELETE', "/api/borrow-requests/{$a->id}", [], $this->superadmin)->assertStatus(200);
        $this->assertSame('cancelled', $a->fresh()->status);

        $c = $this->request($this->studentC, $this->classB, 'pending_instructor');
        $this->send('POST', "/api/borrow-requests/{$c->id}/reject", ['reason' => 'Lab closed'], $this->superadmin)->assertStatus(200);
        $this->assertSame('rejected', $c->fresh()->status);
    }

    public function test_admin_may_approve_decline_and_cancel_any_class(): void
    {
        // Admins approve, decline and cancel requests from every class, like the superadmin.
        $a = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $this->send('POST', "/api/borrow-requests/{$a->id}/approve", [], $this->admin)->assertStatus(200);
        $read = $this->read("/api/borrow-requests/{$a->id}", $this->custodian);
        $this->assertSame('approved_instructor', $read['status']);
        // The log names the admin who approved it, with their role.
        $approved = collect($read['events'])->firstWhere('event', 'approved');
        $this->assertSame((string) $this->admin->id, (string) $approved['actorId']);
        $this->assertSame('admin', $approved['actorRole']);
        $this->assertSame(trim($this->admin->first_name . ' ' . $this->admin->last_name), $approved['actorName']);

        $c = $this->request($this->studentC, $this->classB, 'pending_instructor');
        $this->send('POST', "/api/borrow-requests/{$c->id}/reject", ['reason' => 'Lab closed'], $this->admin)->assertStatus(200);
        $this->assertSame('rejected', $c->fresh()->status);
        $this->assertSame('Lab closed', $c->fresh()->reject_reason);
        $this->assertSame('admin', DB::table('borrow_request_events')->where('borrow_request_id', $c->id)->where('event', 'rejected')->value('actor_role'));

        // An admin cancels another class's approved request; who did it is kept.
        $x = $this->request($this->studentC, $this->classB, 'approved_instructor');
        $res = $this->decrypt($this->send('DELETE', "/api/borrow-requests/{$x->id}", [], $this->admin)->assertStatus(200));
        $this->assertSame('cancelled', $x->fresh()->status);
        $this->assertSame((string) $this->admin->id, (string) $x->fresh()->cancelled_by);
        $this->assertSame((string) $this->admin->id, $res['cancelledBy']['id']);
        $this->assertSame('admin', DB::table('borrow_request_events')->where('borrow_request_id', $x->id)->where('event', 'cancelled')->value('actor_role'));

        // Custodians still may not decide or cancel.
        $b = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $this->send('DELETE', "/api/borrow-requests/{$b->id}", [], $this->custodian)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$b->id}/approve", [], $this->custodian)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$b->id}/reject", ['reason' => 'No'], $this->custodian)->assertStatus(403);
        $this->assertSame('pending_instructor', $b->fresh()->status);
    }

    public function test_only_storeroom_roles_release_hand_over_inspect_and_mark_missing(): void
    {
        $req = $this->request($this->studentA, $this->classA, 'approved_instructor');
        foreach ([$this->instructor, $this->studentA] as $as) {
            $this->send('POST', "/api/borrow-requests/{$req->id}/release", [], $as)->assertStatus(403);
            $this->send('POST', "/api/borrow-requests/{$req->id}/pickup", [], $as)->assertStatus(403);
        }
        $this->assertSame('approved_instructor', $req->fresh()->status);

        $this->send('POST', "/api/borrow-requests/{$req->id}/release", [], $this->admin)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$req->id}/pickup", [], $this->superadmin)->assertStatus(200);
        $this->assertSame('borrowed', $this->read("/api/borrow-requests/{$req->id}", $this->studentA)['status']);

        $inspect = ['items' => [['itemId' => $this->itemId, 'status' => 'good']]];
        foreach ([$this->instructor, $this->studentA] as $as) {
            $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", $inspect, $as)->assertStatus(403);
            $this->send('POST', "/api/borrow-requests/{$req->id}/missing", [], $as)->assertStatus(403);
        }
        $this->assertSame('borrowed', $req->fresh()->status);
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", ['items' => [['itemId' => $this->itemId, 'status' => 'lost']]], $this->admin)->assertStatus(400);
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", $inspect, $this->admin)->assertStatus(200);
        $this->assertSame('returned', $this->read("/api/borrow-requests/{$req->id}", $this->studentA)['status']);
        // Wrong stage now.
        $this->send('POST', "/api/borrow-requests/{$req->id}/release", [], $this->custodian)->assertStatus(409);
    }

    public function test_a_student_cannot_cancel_return_or_view_someone_elses_request(): void
    {
        $pending = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $this->send('DELETE', "/api/borrow-requests/{$pending->id}", [], $this->studentB)->assertStatus(403);
        $this->getJson("/api/borrow-requests/{$pending->id}", $this->auth($this->studentB))->assertStatus(403);
        $this->assertSame('pending_instructor', $pending->fresh()->status);
        $this->assertSame([], $this->read('/api/borrow-requests', $this->studentB)['requests']);

        $pending->update(['status' => 'borrowed']);
        $this->send('POST', "/api/borrow-requests/{$pending->id}/return", [], $this->studentB)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$pending->id}/return", [], $this->instructor)->assertStatus(403);
        $this->assertSame('borrowed', $pending->fresh()->status);

        // The owner can.
        $this->send('POST', "/api/borrow-requests/{$pending->id}/return", [], $this->studentA)->assertStatus(200);
        $this->assertSame('pending_return', $pending->fresh()->status);
    }

    public function test_appeal_only_for_a_declined_request_by_its_owner(): void
    {
        $req = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $this->send('POST', "/api/borrow-requests/{$req->id}/appeal", ['reason' => 'Please'], $this->studentA)->assertStatus(409);

        $this->send('POST', "/api/borrow-requests/{$req->id}/reject", ['reason' => 'Too many'], $this->instructor)->assertStatus(200);
        $this->send('POST', "/api/borrow-requests/{$req->id}/appeal", ['reason' => 'Please'], $this->studentB)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$req->id}/appeal", ['reason' => 'Please'], $this->instructor)->assertStatus(403);
        $this->send('POST', "/api/borrow-requests/{$req->id}/appeal", [], $this->studentA)->assertStatus(400);
        $this->assertSame('rejected', $req->fresh()->status);

        $this->send('POST', "/api/borrow-requests/{$req->id}/appeal", ['reason' => 'Only 1 pan needed'], $this->studentA)->assertStatus(200);
        $this->assertSame('pending_appeal', $this->read("/api/borrow-requests/{$req->id}", $this->instructor)['status']);
        $this->assertSame(1, (int) $req->fresh()->appeal_count);
        $this->send('POST', "/api/borrow-requests/{$req->id}/approve", [], $this->instructor)->assertStatus(200);
        $this->assertSame('approved_instructor', $req->fresh()->status);
    }

    public function test_send_reminder_is_refused_for_a_request_that_is_not_overdue(): void
    {
        // BUG: sendOverdueReminder (BorrowRequestController.php:1119-1146) has no stage or date check.
        // A "please return your overdue items" notification and email go out for a request that is
        // still pending (or already returned / not yet due).
        $pending = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $res = $this->send('POST', "/api/borrow-requests/{$pending->id}/send-reminder", [], $this->custodian);
        $this->assertTrue($res->status() >= 400 && $res->status() < 500,
            "An overdue reminder for a pending, not-yet-borrowed request returned {$res->status()}.");
    }

    public function test_overdue_reminder_is_staff_only_and_notifies_the_student(): void
    {
        $req = $this->request($this->studentA, $this->classA, 'borrowed', 1, [
            'borrow_date' => Carbon::now()->subDays(3), 'return_date' => Carbon::now()->subDay(),
        ]);
        foreach ([$this->instructor, $this->studentA, $this->studentB] as $as) {
            $this->send('POST', "/api/borrow-requests/{$req->id}/send-reminder", [], $as)->assertStatus(403);
        }
        $res = $this->send('POST', "/api/borrow-requests/{$req->id}/send-reminder", [], $this->custodian)->assertStatus(200);
        $this->assertSame(1, $this->decrypt($res)['reminderCount']);
        $this->send('POST', "/api/borrow-requests/{$req->id}/send-reminder", [], $this->admin)->assertStatus(200);
        $this->assertSame(2, (int) $req->fresh()->reminder_count);

        $notes = $this->read('/api/notifications', $this->studentA)['notifications'];
        $this->assertNotEmpty(array_filter($notes, fn ($n) => $n['borrowRequestId'] === (string) $req->id));
    }

    public function test_marking_a_request_missing_opens_cases_at_one_to_three(): void
    {
        $req = $this->request($this->studentA, $this->classA, 'borrowed', 2);
        $this->send('POST', "/api/borrow-requests/{$req->id}/missing", [], $this->custodian)->assertStatus(200);

        $case = ReplacementObligation::where('borrow_request_id', $req->id)->sole();
        $this->assertSame([2, 3, 6, 'missing'], [$case->quantity, $case->ratio, $case->amount, $case->type]);
        $this->assertSame('missing', $this->read("/api/borrow-requests/{$req->id}", $this->studentA)['status']);
        // Marking it again is the wrong stage.
        $this->send('POST', "/api/borrow-requests/{$req->id}/missing", [], $this->custodian)->assertStatus(409);
    }

    public function test_replacement_due_date_change_is_staff_only_and_validated(): void
    {
        $case = $this->openCase();
        $reqId = $case->borrow_request_id;
        $due = Carbon::now()->addDays(20)->toDateString();

        foreach ([$this->instructor, $this->studentA] as $as) {
            $this->send('PATCH', "/api/borrow-requests/{$reqId}/due-date", ['itemId' => $this->itemId, 'dueDate' => $due], $as)->assertStatus(403);
        }
        $this->send('PATCH', "/api/borrow-requests/{$reqId}/due-date", ['itemId' => $this->itemId, 'dueDate' => 'soon'], $this->custodian)->assertStatus(400);
        $this->send('PATCH', "/api/borrow-requests/{$reqId}/due-date", ['itemId' => 999999, 'dueDate' => $due], $this->custodian)->assertStatus(404);
        $this->send('PATCH', "/api/borrow-requests/{$reqId}/due-date", ['itemId' => $this->itemId, 'dueDate' => $due], $this->superadmin)->assertStatus(200);
        $this->assertSame($due, $case->fresh()->due_date->toDateString());
    }

    // ── replacement cases ───────────────────────────────────────────────────

    public function test_only_custodian_admin_superadmin_record_pieces_received(): void
    {
        $case = $this->openCase();
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 1], $this->studentA)->assertStatus(403);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 1], $this->instructor)->assertStatus(403);
        $this->assertSame(0, (int) $case->fresh()->amount_paid);

        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'cash', 'amountPaid' => 1], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 0], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 3], $this->superadmin)->assertStatus(200);

        $read = $this->read("/api/replacement-obligations/{$case->id}", $this->studentA)['obligation'];
        $this->assertSame('replaced', $read['status']);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}", ['resolutionType' => 'replacement', 'amountPaid' => 1], $this->custodian)->assertStatus(409);
        $this->send('PATCH', '/api/replacement-obligations/999999', ['resolutionType' => 'replacement'], $this->custodian)->assertStatus(404);
    }

    public function test_students_cannot_change_a_cases_ratio_price_or_ping(): void
    {
        $case = $this->openCase();
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}/price", ['unitPrice' => 1, 'reason' => 'Cheaper'], $this->studentA)->assertStatus(403);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}/ratio", ['ratio' => 1, 'reason' => 'Less'], $this->studentA)->assertStatus(403);
        $this->send('POST', "/api/replacement-obligations/{$case->id}/ping", ['message' => 'Hello there'], $this->studentA)->assertStatus(403);
        $this->assertSame([3, 250.0], [$case->fresh()->ratio, (float) $case->fresh()->unit_price]);
        // Another student cannot even read it.
        $this->getJson("/api/replacement-obligations/{$case->id}", $this->auth($this->studentB))->assertStatus(403);
    }

    public function test_instructor_cannot_change_the_price_of_another_classes_case(): void
    {
        $case = $this->openCase($this->classB);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}/price", ['unitPrice' => 1, 'reason' => 'Not mine'], $this->instructor)->assertStatus(403);
        $this->assertSame(250.0, (float) $case->fresh()->unit_price);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}/price", ['unitPrice' => 300, 'reason' => 'New price'], $this->otherInstructor)->assertStatus(200);
        $this->assertEquals(300, $this->read("/api/replacement-obligations/{$case->id}", $this->custodian)['obligation']['unitPrice']);
        $this->send('PATCH', "/api/replacement-obligations/{$case->id}/price", ['unitPrice' => -5, 'reason' => 'Neg'], $this->superadmin)->assertStatus(400);
    }

    // ── walk-ins ────────────────────────────────────────────────────────────

    private function walkInBody(array $over = []): array
    {
        return array_merge([
            'studentName' => 'Walk-in Guest',
            'returnDate' => $this->day . 'T17:00:00+08:00',
            'items' => [['itemId' => $this->itemId, 'name' => 'Sheet Pan', 'quantity' => 1]],
        ], $over);
    }

    public function test_walk_ins_are_recorded_by_custodian_instructor_admin_and_superadmin(): void
    {
        foreach ([$this->custodian, $this->instructor, $this->admin, $this->superadmin] as $as) {
            $ref = $this->decrypt($this->send('POST', '/api/walk-in-transactions', $this->walkInBody(), $as)->assertStatus(201))['id'];
            $refs = array_column($this->read('/api/walk-in-transactions', $as)['walkIns'], 'id');
            $this->assertContains($ref, $refs);
        }
        $this->assertSame(6, (int) DB::table('inventory_items')->where('id', $this->itemId)->value('quantity'));

        // Admins record walk-ins and see every one of them.
        $this->assertCount(4, $this->read('/api/walk-in-transactions', $this->admin)['walkIns']);

        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(), $this->studentA)->assertStatus(403);
        $this->getJson('/api/walk-in-transactions', $this->auth($this->studentA))->assertStatus(403);
    }

    public function test_walk_in_validation_is_4xx(): void
    {
        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['items' => []]), $this->custodian)->assertStatus(400);
        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['returnDate' => null]), $this->custodian)->assertStatus(400);
        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['studentName' => '']), $this->custodian)->assertStatus(400);
        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['items' => [['itemId' => $this->itemId, 'name' => 'Sheet Pan', 'quantity' => 0]]]), $this->custodian)->assertStatus(400);
        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['items' => [['itemId' => 999999, 'name' => 'Ghost', 'quantity' => 1]]]), $this->custodian)->assertStatus(409);
        $this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['items' => [['itemId' => $this->itemId, 'name' => 'Sheet Pan', 'quantity' => 11]]]), $this->custodian)->assertStatus(409);
        $this->assertSame(0, DB::table('walk_in_transactions')->count());
    }

    public function test_walk_in_return_date_cannot_be_before_the_borrow_date(): void
    {
        // BUG: WalkInTransactionController::store validates returnDate only as 'required|date'
        // (WalkInTransactionController.php:161); a return date before the borrow date is accepted and
        // the walk-in is created already overdue.
        $res = $this->send('POST', '/api/walk-in-transactions', $this->walkInBody([
            'borrowDate' => $this->day . 'T08:00:00+08:00',
            'returnDate' => Carbon::parse($this->day)->subDays(5)->toDateString() . 'T17:00:00+08:00',
        ]), $this->custodian);
        $this->assertTrue($res->status() >= 400 && $res->status() < 500, "Return before borrow was accepted ({$res->status()}).");
    }

    public function test_walk_in_return_role_and_scope_checks(): void
    {
        $ref = $this->decrypt($this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['classCode' => 'CK-201']), $this->custodian)->assertStatus(201))['id'];
        $back = ['items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'good']]];

        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", $back, $this->studentA)->assertStatus(403);
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", $back, $this->instructor)->assertStatus(404); // not their class
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", ['items' => [['itemId' => (string) $this->itemId, 'inspectionStatus' => 'lost']]], $this->custodian)->assertStatus(400);
        $this->assertSame('borrowed', DB::table('walk_in_transactions')->where('reference', $ref)->value('status'));

        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", $back, $this->otherInstructor)->assertStatus(200);
        $row = collect($this->read('/api/walk-in-transactions', $this->custodian)['walkIns'])->firstWhere('id', $ref);
        $this->assertSame('returned', $row['status']);
        $this->send('POST', "/api/walk-in-transactions/{$ref}/return", $back, $this->custodian)->assertStatus(409);
        $this->send('POST', '/api/walk-in-transactions/W-NOPE00/return', $back, $this->custodian)->assertStatus(404);

        // Admins return any class's walk-in, and the equipment goes back.
        $before = (int) DB::table('inventory_items')->where('id', $this->itemId)->value('quantity');
        $ref2 = $this->decrypt($this->send('POST', '/api/walk-in-transactions', $this->walkInBody(['classCode' => 'CK-201']), $this->custodian)->assertStatus(201))['id'];
        $returned = $this->decrypt($this->send('POST', "/api/walk-in-transactions/{$ref2}/return", $back, $this->admin)->assertStatus(200));
        $this->assertSame('returned', DB::table('walk_in_transactions')->where('reference', $ref2)->value('status'));
        // Who lent it and who checked the return are both kept.
        $this->assertSame(trim($this->admin->first_name . ' ' . $this->admin->last_name), $returned['returnedBy']);
        $this->assertSame('admin', $returned['returnedByRole']);
        $this->assertSame('custodian', $returned['recordedByRole']);
        $row = collect($this->read('/api/walk-in-transactions', $this->custodian)['walkIns'])->firstWhere('id', $ref2);
        $this->assertSame($returned['returnedBy'], $row['returnedBy']);
        // The first walk-in above was checked by the other instructor.
        $first = collect($this->read('/api/walk-in-transactions', $this->custodian)['walkIns'])->firstWhere('id', $ref);
        $this->assertSame('instructor', $first['returnedByRole']);
        $this->assertSame($before, (int) DB::table('inventory_items')->where('id', $this->itemId)->value('quantity'));
    }

    // ── support tickets ─────────────────────────────────────────────────────

    public function test_a_support_ticket_is_private_to_its_owner_and_the_superadmin(): void
    {
        $ticket = $this->decrypt($this->send('POST', '/api/support', ['subject' => 'Cannot book', 'message' => 'The date picker is empty'], $this->studentA)->assertStatus(201));
        $id = $ticket['id'];

        $this->assertSame([$id], array_column($this->read('/api/support', $this->studentA)['tickets'], 'id'));
        $this->assertSame([], $this->read('/api/support', $this->studentB)['tickets']);
        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'message' => 'Me too'], $this->studentB)->assertStatus(403);
        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'status' => 'closed'], $this->instructor)->assertStatus(403);

        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'message' => 'Fixed, try again', 'status' => 'in_progress', 'markRead' => true], $this->superadmin)->assertStatus(200);

        $mine = $this->read('/api/support', $this->studentA)['tickets'][0];
        $this->assertSame('in_progress', $mine['status']);
        $this->assertSame(1, $mine['unreadByStudent']);
        $this->assertSame(0, $mine['unreadBySuperadmin']);
        $this->assertSame(['The date picker is empty', 'Fixed, try again'], array_column($mine['messages'], 'body'));
        $this->assertSame('superadmin', $mine['messages'][1]['sender']);

        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'markRead' => true], $this->studentA)->assertStatus(200);
        $this->assertSame(0, $this->read('/api/support', $this->studentA)['tickets'][0]['unreadByStudent']);
    }

    public function test_an_owner_reply_reopens_a_resolved_ticket(): void
    {
        $id = $this->decrypt($this->send('POST', '/api/support', ['subject' => 'Pans', 'message' => 'Where?'], $this->instructor)->assertStatus(201))['id'];
        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'status' => 'resolved'], $this->superadmin)->assertStatus(200);
        $this->assertSame('resolved', $this->read('/api/support', $this->instructor)['tickets'][0]['status']);

        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'message' => 'Still missing'], $this->instructor)->assertStatus(200);
        $t = $this->read('/api/support', $this->superadmin)['tickets'][0];
        $this->assertSame(['open', 'instructor'], [$t['status'], $t['ownerRole']]);
        $this->assertSame(2, $t['unreadBySuperadmin']);
    }

    public function test_support_validation_is_400(): void
    {
        $this->send('POST', '/api/support', ['message' => 'No subject'], $this->studentA)->assertStatus(400);
        $this->send('POST', '/api/support', ['subject' => 'No message'], $this->studentA)->assertStatus(400);
        $id = $this->decrypt($this->send('POST', '/api/support', ['subject' => 'S', 'message' => 'M'], $this->studentA)->assertStatus(201))['id'];
        $this->send('PATCH', '/api/support', ['ticketId' => $id, 'status' => 'deleted'], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', '/api/support', ['ticketId' => 999999, 'message' => 'x'], $this->superadmin)->assertStatus(400);
        $this->send('PATCH', '/api/support', ['message' => 'x'], $this->superadmin)->assertStatus(400);
        $this->assertSame('open', $this->read('/api/support', $this->studentA)['tickets'][0]['status']);
    }

    public function test_a_reply_response_includes_the_new_message(): void
    {
        // BUG: updateTicket eager-loads messages before saving the reply (SupportTicketController.php:118)
        // and returns that stale relation (line 167), so the response leaves out the message just sent.
        $id = $this->decrypt($this->send('POST', '/api/support', ['subject' => 'S', 'message' => 'First'], $this->studentA)->assertStatus(201))['id'];
        $res = $this->decrypt($this->send('PATCH', '/api/support', ['ticketId' => $id, 'message' => 'Second'], $this->studentA)->assertStatus(200));
        $this->assertSame(['First', 'Second'], array_column($res['messages'], 'body'));
    }

    public function test_admin_answers_the_support_inbox_like_the_superadmin(): void
    {
        // The support desk is the superadmin and admins: both see every ticket.
        $a = $this->decrypt($this->send('POST', '/api/support', ['subject' => 'Student asks', 'message' => 'M'], $this->studentA)->assertStatus(201))['id'];
        $b = $this->decrypt($this->send('POST', '/api/support', ['subject' => 'Instructor asks', 'message' => 'M'], $this->instructor)->assertStatus(201))['id'];
        $subjects = array_column($this->read('/api/support', $this->admin)['tickets'], 'subject');
        $this->assertEqualsCanonicalizing(['Student asks', 'Instructor asks'], $subjects);

        // An admin's reply lands on the desk side under the admin's own name,
        // marks the ticket read for the desk and unread for the student.
        $res = $this->decrypt($this->send('PATCH', '/api/support', ['ticketId' => $a, 'message' => 'Admin here', 'status' => 'in_progress', 'markRead' => true], $this->admin)->assertStatus(200));
        $last = end($res['messages']);
        $this->assertSame('superadmin', $last['sender']);
        $this->assertSame((string) $this->admin->id, $last['senderId']);
        $this->assertSame(trim($this->admin->first_name . ' ' . $this->admin->last_name), trim($last['senderName']));
        $this->assertSame('in_progress', $res['status']);
        $this->assertSame(0, $res['unreadBySuperadmin']);
        $this->assertSame(1, $res['unreadByStudent']);

        // The student sees the admin's reply; another student still sees nothing.
        $mine = $this->read('/api/support', $this->studentA)['tickets'];
        $this->assertSame(['Admin here'], array_slice(array_column($mine[0]['messages'], 'body'), -1));
        $this->assertSame([], $this->read('/api/support', $this->studentC)['tickets']);
        $this->send('PATCH', '/api/support', ['ticketId' => $a, 'message' => 'Not mine'], $this->studentC)->assertStatus(403);

        // Custodians are not on the desk.
        $this->send('PATCH', '/api/support', ['ticketId' => $b, 'message' => 'Custodian here'], $this->custodian)->assertStatus(403);
    }

    // ── notifications ───────────────────────────────────────────────────────

    private function notify(User $u, string $title): Notification
    {
        return Notification::create([
            'user_id' => $u->id, 'audience_role' => $u->role, 'type' => 'system',
            'title' => $title, 'message' => $title, 'is_read' => false,
        ]);
    }

    public function test_notifications_are_marked_read_only_by_their_owner(): void
    {
        $a1 = $this->notify($this->studentA, 'One');
        $this->notify($this->studentA, 'Two');
        $b1 = $this->notify($this->studentB, 'Theirs');

        $this->assertSame(2, $this->read('/api/notifications', $this->studentA)['unreadCount']);
        $this->send('POST', "/api/notifications/{$b1->id}/read", [], $this->studentA)->assertStatus(404);
        $this->send('POST', "/api/notifications/{$a1->id}/read", [], $this->superadmin)->assertStatus(404);
        $this->assertFalse((bool) $b1->fresh()->is_read);

        $this->send('POST', "/api/notifications/{$a1->id}/read", [], $this->studentA)->assertStatus(200);
        $list = $this->read('/api/notifications', $this->studentA);
        $this->assertSame(1, $list['unreadCount']);
        $one = collect($list['notifications'])->firstWhere('id', (string) $a1->id);
        $this->assertTrue($one['isRead']);
        $this->assertNotNull($one['readAt']);

        $res = $this->send('PATCH', '/api/notifications', [], $this->studentA)->assertStatus(200);
        $this->assertSame(1, $this->decrypt($res)['markedCount']);
        $this->assertSame(0, $this->read('/api/notifications', $this->studentA)['unreadCount']);
        $this->assertSame(1, $this->read('/api/notifications', $this->studentB)['unreadCount'], "Another user's are untouched");
        $this->assertSame(['Theirs'], array_column($this->read('/api/notifications', $this->studentB)['notifications'], 'title'));
    }

    // ── cart ────────────────────────────────────────────────────────────────

    public function test_cart_quantity_updates_are_clamped_and_saved(): void
    {
        $this->send('POST', '/api/cart', ['itemId' => (string) $this->itemId, 'name' => 'Sheet Pan', 'quantity' => 2, 'maxQuantity' => 5], $this->studentA)->assertStatus(200);

        $this->send('PATCH', '/api/cart', ['itemId' => (string) $this->itemId, 'quantity' => 4], $this->studentA)->assertStatus(200);
        $this->assertSame(4, $this->read('/api/cart', $this->studentA)['items'][0]['quantity']);

        $this->send('PATCH', '/api/cart', ['itemId' => (string) $this->itemId, 'quantity' => 50], $this->studentA)->assertStatus(200);
        $this->assertSame(5, $this->read('/api/cart', $this->studentA)['items'][0]['quantity']);

        $this->send('DELETE', '/api/cart?itemId=' . $this->itemId, [], $this->studentA)->assertStatus(200);
        $this->assertSame([], $this->read('/api/cart', $this->studentA)['items']);
        $this->send('DELETE', '/api/cart?itemId=' . $this->itemId, [], $this->studentA)->assertStatus(404);
    }

    public function test_cart_is_private_to_each_user(): void
    {
        $this->send('POST', '/api/cart', ['itemId' => (string) $this->itemId, 'name' => 'Sheet Pan', 'quantity' => 2, 'maxQuantity' => 5], $this->studentA)->assertStatus(200);

        $this->assertSame([], $this->read('/api/cart', $this->studentB)['items']);
        $this->send('PATCH', '/api/cart', ['itemId' => (string) $this->itemId, 'quantity' => 1], $this->studentB)->assertStatus(404);
        $this->send('DELETE', '/api/cart?itemId=' . $this->itemId, [], $this->studentB)->assertStatus(404);
        $this->send('DELETE', '/api/cart', [], $this->studentB)->assertStatus(200); // clears only B's cart

        $this->assertSame(2, $this->read('/api/cart', $this->studentA)['items'][0]['quantity']);
    }

    public function test_cart_validation_is_400(): void
    {
        $this->send('POST', '/api/cart', ['name' => 'Sheet Pan', 'maxQuantity' => 5], $this->studentA)->assertStatus(400);
        $this->send('POST', '/api/cart', ['itemId' => '1', 'name' => 'Sheet Pan', 'maxQuantity' => 0], $this->studentA)->assertStatus(400);
        $this->send('PATCH', '/api/cart', ['itemId' => '1', 'quantity' => 0], $this->studentA)->assertStatus(400);
        $this->send('PATCH', '/api/cart', ['quantity' => 2], $this->studentA)->assertStatus(400);
        $this->assertSame([], $this->read('/api/cart', $this->studentA)['items']);
    }

    // ── what students may see ───────────────────────────────────────────────

    public function test_students_cannot_read_staff_lists_or_other_students_records(): void
    {
        $mine = $this->request($this->studentA, $this->classA, 'pending_instructor');
        $theirs = $this->request($this->studentB, $this->classA, 'borrowed');

        foreach (['/api/users', "/api/users/{$this->studentB->id}", '/api/class-codes', "/api/class-codes/{$this->classA}",
                  '/api/walk-in-transactions', '/api/inventory/borrowers', '/api/inventory/items', '/api/security/sessions'] as $uri) {
            $this->getJson($uri, $this->auth($this->studentA))->assertStatus(403);
        }
        $this->getJson("/api/borrow-requests/{$theirs->id}", $this->auth($this->studentA))->assertStatus(403);
        $this->assertSame([(string) $mine->id], array_column($this->read('/api/borrow-requests?limit=100', $this->studentA)['requests'], 'id'));
    }

    public function test_list_endpoints_answer_a_zero_limit_without_a_500(): void
    {
        // BUG: limit=0 divides by zero when the page count is worked out:
        // UserController::getAll (UserController.php:124), ClassCodeController::getAll (:101),
        // BorrowRequestController::list (:400). A bad query string should be a 4xx (or be clamped).
        $statuses = [];
        foreach (['/api/users?limit=0', '/api/class-codes?limit=0', '/api/borrow-requests?limit=0'] as $uri) {
            $statuses[$uri] = $this->getJson($uri, $this->auth($this->superadmin))->status();
        }
        $this->assertEmpty(array_filter($statuses, fn ($s) => $s >= 500), 'Statuses: ' . json_encode($statuses));
    }
}

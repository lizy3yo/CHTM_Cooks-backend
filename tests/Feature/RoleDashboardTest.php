<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The read-only role dashboards: who may read each one, and that the
 * instructor and student figures stay inside their own scope.
 */
class RoleDashboardTest extends TestCase
{
    use RefreshDatabase;

    private int $itemId;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        $owner = $this->user('custodian');
        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $owner->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $role, array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $attrs));
    }

    private function auth(User $user): array
    {
        $secret = env('JWT_SECRET', 'test-secret-key-that-is-long-enough-for-jwt');
        return ['Authorization' => 'Bearer ' . JwtHelper::sign(['userId' => $user->id], $secret)];
    }

    private function decrypt($response): array
    {
        $data = $response->json();
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $plain = openssl_decrypt(
            base64_decode($data['payload']), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            base64_decode($data['iv']), base64_decode($data['tag'])
        );
        return json_decode($plain, true);
    }

    private function classFor(User $instructor, string $code, array $students = [], int $max = 40): int
    {
        $id = DB::table('class_codes')->insertGetId([
            'code' => $code, 'course_code' => $code, 'course_name' => 'Kitchen ' . $code,
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => $max, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $id, 'user_id' => $instructor->id]);
        foreach ($students as $s) DB::table('class_code_student')->insert(['class_code_id' => $id, 'user_id' => $s->id]);
        return $id;
    }

    private function request(User $student, int $classId, ?User $instructor, string $status, array $attrs = [], int $qty = 1): BorrowRequest
    {
        $req = BorrowRequest::create(array_merge([
            'student_id' => $student->id,
            'class_code_id' => $classId,
            'instructor_id' => $instructor?->id,
            'purpose' => 'Practical exam',
            'borrow_date' => Carbon::now()->addDays(2),
            'return_date' => Carbon::now()->addDays(2)->setTime(17, 0),
            'status' => $status,
            'created_by' => $student->id,
        ], $attrs));
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->itemId,
            'name' => 'Chef Knife', 'quantity' => $qty, 'category' => 'Knives',
        ]);
        return $req;
    }

    // ── Access ──────────────────────────────────────────────────────────

    public function test_each_dashboard_is_only_for_its_role(): void
    {
        $this->getJson('/api/dashboard/superadmin')->assertStatus(401);
        $this->getJson('/api/dashboard/instructor')->assertStatus(401);
        $this->getJson('/api/dashboard/student')->assertStatus(401);

        $student = $this->user('student');
        $instructor = $this->user('instructor');
        foreach (['admin', 'custodian', 'instructor', 'student'] as $role) {
            $this->getJson('/api/dashboard/superadmin', $this->auth($role === 'student' ? $student : ($role === 'instructor' ? $instructor : $this->user($role))))->assertStatus(403);
        }
        $this->getJson('/api/dashboard/instructor', $this->auth($student))->assertStatus(403);
        $this->getJson('/api/dashboard/instructor', $this->auth($this->user('custodian')))->assertStatus(403);
        $this->getJson('/api/dashboard/student', $this->auth($instructor))->assertStatus(403);
        $this->getJson('/api/dashboard/student', $this->auth($this->user('superadmin')))->assertStatus(403);
    }

    // ── Instructor scope ────────────────────────────────────────────────

    public function test_instructor_sees_only_their_own_classes_and_students(): void
    {
        $me = $this->user('instructor');
        $other = $this->user('instructor');
        $mine = [$this->user('student'), $this->user('student')];
        $theirs = $this->user('student');
        $myClass = $this->classFor($me, 'HPC101', $mine);
        $theirClass = $this->classFor($other, 'HPC102', [$theirs]);

        $this->request($mine[0], $myClass, $me, 'pending_instructor', [], 2);
        $this->request($mine[1], $myClass, $me, 'borrowed', ['picked_up_at' => Carbon::now()->subDays(2), 'return_date' => Carbon::now()->subDay()], 3);
        $this->request($theirs, $theirClass, $other, 'pending_instructor', [], 5);
        $this->request($theirs, $theirClass, $other, 'borrowed', ['picked_up_at' => Carbon::now()->subDay(), 'return_date' => Carbon::now()->subHours(2)], 4);

        $res = $this->getJson('/api/dashboard/instructor', $this->auth($me))->assertOk();
        $data = $this->decrypt($res);

        $this->assertSame(1, $data['pipeline']['waiting']);
        $this->assertSame(1, $data['pipeline']['borrowed']);
        $this->assertSame(1, $data['pipeline']['overdue']);
        $this->assertSame(3, $data['pipeline']['piecesOut']);
        $this->assertSame(2, $data['students']['total']);
        $this->assertSame(1, $data['students']['classes']);
        $this->assertSame(1, $data['tasks']['counts']['approve']);
        $this->assertSame(1, $data['tasks']['counts']['overdue']);
        $this->assertCount(1, $data['classes']);
        $this->assertSame('HPC101 - A', $data['classes'][0]['label']);
        $this->assertSame(1, $data['classes'][0]['out']);
        $this->assertSame(3, $data['equipmentOut']['pieces']);
        $this->assertSame(1, $data['watch']['counts']['overdue']);
        $names = collect($data['watch']['rows'])->pluck('studentId')->all();
        $this->assertNotContains((string) $theirs->id, $names);
        $this->assertCount(30, $data['trend']['current']);
        $this->assertCount(14, $data['kpiHistory']['waiting']);
        $this->assertSame(1, end($data['kpiHistory']['waiting']));
    }

    // ── Superadmin ──────────────────────────────────────────────────────

    public function test_superadmin_sees_the_whole_system(): void
    {
        $sa = $this->user('superadmin');
        $instructor = $this->user('instructor', ['last_login' => Carbon::now()->subDays(200)]);
        $enrolled = $this->user('student');
        $loose = $this->user('student');
        $this->user('student', ['is_active' => false]);
        $class = $this->classFor($instructor, 'HME116', [$enrolled], 1);
        $this->request($enrolled, $class, $instructor, 'pending_instructor');

        $data = $this->decrypt($this->getJson('/api/dashboard/superadmin', $this->auth($sa))->assertOk());

        $this->assertSame(User::count(), $data['users']['total']);
        $this->assertSame(3, $data['users']['byRole']['student']);
        $this->assertSame(1, $data['users']['inactive']);
        $this->assertSame(1, $data['classes']['active']);
        $this->assertSame(1, $data['classes']['studentsEnrolled']);
        $this->assertSame(1, $data['requests']['thisMonth']);
        $this->assertCount(14, $data['users']['history']);
        $this->assertCount(30, $data['signIns']['current']);

        $rows = collect($data['tasks']['rows']['ppl'])->map(fn ($r) => $r['type'] . ':' . $r['id'])->all();
        $this->assertContains('no_class:' . $loose->id, $rows);
        $this->assertContains('dormant:' . $instructor->id, $rows);
        $this->assertContains('full_class:' . $class, $rows);
        $this->assertNotContains('no_class:' . $enrolled->id, $rows);
    }

    // ── Student ─────────────────────────────────────────────────────────

    public function test_student_gets_their_own_trust_history_and_replacements(): void
    {
        $instructor = $this->user('instructor');
        $me = $this->user('student');
        $other = $this->user('student');
        $class = $this->classFor($instructor, 'HPC105', [$me, $other]);
        $late = $this->request($me, $class, $instructor, 'returned', [
            'picked_up_at' => Carbon::now()->subDays(3),
            'return_date' => Carbon::now()->subDays(3)->setTime(17, 0),
            'returned_at' => Carbon::now()->subDays(1),
        ]);
        DB::table('replacement_obligations')->insert([
            'borrow_request_id' => $late->id, 'student_id' => $other->id, 'item_id' => $this->itemId,
            'item_name' => 'Chef Knife', 'quantity' => 1, 'type' => 'missing', 'status' => 'pending',
            'amount' => 1, 'amount_paid' => 0, 'incident_date' => now(), 'created_by' => $instructor->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $data = $this->decrypt($this->getJson('/api/dashboard/student', $this->auth($me))->assertOk());

        $this->assertNotEmpty($data['trust']['weekly']);
        $this->assertCount(14, $data['trust']['daily']);
        // Two days late: the score drops from 100 once the late return is recorded.
        $this->assertSame(100, $data['trust']['daily'][0]);
        $this->assertLessThan(100, end($data['trust']['daily']));
        // Another student's replacement never shows up here.
        $this->assertSame([], $data['replacements']['pending']);
        $this->assertSame(Carbon::today('Asia/Manila')->addDays(2)->format('Y-m-d'), $data['booking']['earliest']);
    }
}

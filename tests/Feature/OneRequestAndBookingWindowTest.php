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
 * Students keep one request at a time (a borrowed request still counts), and
 * book from the day after tomorrow or the day after that (max-advance setting, 3 days).
 */
class OneRequestAndBookingWindowTest extends TestCase
{
    use RefreshDatabase;

    private int $classCodeId;
    private int $itemId;
    private User $student;
    private User $instructor;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }

        $this->student = $this->user('student');
        $this->instructor = $this->user('instructor');

        $this->classCodeId = DB::table('class_codes')->insertGetId([
            'code' => 'CK-101', 'course_code' => 'CK101', 'course_name' => 'Kitchen Basics',
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert([
            'class_code_id' => $this->classCodeId, 'user_id' => $this->instructor->id,
        ]);

        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $this->student->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true]);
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

    /** Mirrors the frontend: every mutating request body is AES-GCM encrypted. */
    private function encrypt(array $body): array
    {
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode((object) $body), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        return [
            'payload' => base64_encode($cipher),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'timestamp' => time(),
        ];
    }

    private function request(string $status, array $attrs = [], int $quantity = 4): BorrowRequest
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

        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->itemId,
            'name' => 'Chef Knife', 'quantity' => $quantity, 'category' => 'Knives',
        ]);

        return $req;
    }

    private function submit(Carbon $day)
    {
        return $this->postJson('/api/borrow-requests', $this->encrypt([
            'classCodeId' => $this->classCodeId,
            'purpose' => 'Lab',
            'borrowDate' => $day->copy()->setTime(9, 0)->toIso8601String(),
            'returnDate' => $day->copy()->setTime(17, 0)->toIso8601String(),
            'items' => [['itemId' => $this->itemId, 'quantity' => 1]],
        ]), $this->auth($this->student));
    }

    private function enroll(): void
    {
        DB::table('class_code_student')->insert([
            'class_code_id' => $this->classCodeId, 'user_id' => $this->student->id,
        ]);
    }

    public function test_the_picked_time_is_the_labs_own_clock(): void
    {
        $this->enroll();
        $day = Carbon::today('Asia/Manila')->addDays(2)->format('Y-m-d');

        // Exactly what the form sends: no time zone.
        $res = $this->postJson('/api/borrow-requests', $this->encrypt([
            'classCodeId' => $this->classCodeId,
            'purpose' => 'Lab',
            'borrowDate' => "{$day}T08:00:00",
            'returnDate' => "{$day}T17:00:00",
            'items' => [['itemId' => $this->itemId, 'quantity' => 1]],
        ]), $this->auth($this->student));

        $res->assertStatus(201);
        $saved = BorrowRequest::latest('id')->first();
        $this->assertSame("{$day} 08:00", $saved->borrow_date->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $this->assertSame("{$day} 17:00", $saved->return_date->timezone('Asia/Manila')->format('Y-m-d H:i'));
        $this->assertTrue(Carbon::parse($this->decrypt($res)['returnDate'])->equalTo(Carbon::parse("{$day} 17:00", 'Asia/Manila')));
    }

    public function test_a_refused_form_says_why(): void
    {
        $this->enroll();
        $res = $this->postJson('/api/borrow-requests', $this->encrypt([
            'classCodeId' => $this->classCodeId,
            'borrowDate' => now('Asia/Manila')->addDays(2)->format('Y-m-d') . 'T08:00:00',
            'returnDate' => now('Asia/Manila')->addDays(2)->format('Y-m-d') . 'T17:00:00',
            'items' => [['itemId' => $this->itemId, 'quantity' => 1]],
        ]), $this->auth($this->student));

        $res->assertStatus(400);
        $body = $this->decrypt($res);
        $this->assertSame('The purpose field is required.', $body['error']);
        $this->assertArrayHasKey('purpose', $body['details']);
    }

    public function test_borrowed_request_blocks_a_new_one_until_returned(): void
    {
        $this->enroll();
        $open = $this->request('borrowed');

        $blocked = $this->submit(Carbon::today('Asia/Manila')->addDays(2));
        $blocked->assertStatus(403);
        $this->assertSame('REQUEST_IN_PROGRESS', $this->decrypt($blocked)['code']);

        $open->update(['status' => 'returned']);
        $this->submit(Carbon::today('Asia/Manila')->addDays(2))->assertStatus(201);
    }

    public function test_each_open_stage_blocks_a_new_request(): void
    {
        $this->enroll();
        foreach (['pending_instructor', 'approved_instructor', 'ready_for_pickup', 'pending_return'] as $status) {
            BorrowRequest::query()->delete();
            $this->request($status);
            $res = $this->submit(Carbon::today('Asia/Manila')->addDays(2));
            $res->assertStatus(403);
            $this->assertSame('REQUEST_IN_PROGRESS', $this->decrypt($res)['code'], "{$status} should block");
        }
    }

    public function test_booking_window_is_the_day_after_tomorrow_and_the_next(): void
    {
        $this->enroll();

        $this->assertNotSame(201, $this->submit(Carbon::tomorrow('Asia/Manila'))->status(), 'tomorrow is too soon');
        $this->assertNotSame(201, $this->submit(Carbon::today('Asia/Manila')->addDays(4))->status(), 'four days is too far');
        $this->submit(Carbon::today('Asia/Manila')->addDays(3))->assertStatus(201);
    }
}

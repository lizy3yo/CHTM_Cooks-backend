<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\User;
use App\Services\StudentStatisticsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Part 3 of the inventory review: report numbers that used to be wrong
 * (negative durations, late returns raising trust, month-to-date, filters
 * that only looked at one page) and the new report sections.
 */
class ReportNumbersTest extends TestCase
{
    use RefreshDatabase;

    private User $student;
    private User $instructor;
    private User $custodian;
    private int $classId;
    private int $itemId;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true]);
        $this->instructor = User::factory()->create(['role' => 'instructor', 'is_active' => true]);
        $this->custodian = User::factory()->create(['role' => 'custodian', 'is_active' => true]);
        $this->classId = DB::table('class_codes')->insertGetId([
            'code' => 'CK-101', 'course_code' => 'CK-101', 'course_name' => 'Kitchen Basics', 'section' => 'A',
            'academic_year' => '2026-2027', 'semester' => 'First', 'max_enrollment' => 40,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'unit_price' => 250, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function auth(User $user): array
    {
        $secret = env('JWT_SECRET', 'test-secret-key-that-is-long-enough-for-jwt');
        return ['Authorization' => 'Bearer ' . JwtHelper::sign(['userId' => $user->id], $secret)];
    }

    private function decrypt($response): array
    {
        $data = $response->json();
        if (!isset($data['payload'])) return $data ?? [];
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $plain = openssl_decrypt(base64_decode($data['payload']), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, base64_decode($data['iv']), base64_decode($data['tag']));
        return json_decode($plain, true) ?? [];
    }

    /** A request with fixed timestamps (created n days ago, etc.). */
    private function request(array $times, string $status = 'returned', string $item = 'Chef Knife'): BorrowRequest
    {
        $req = BorrowRequest::create([
            'student_id' => $this->student->id, 'instructor_id' => $this->instructor->id,
            'class_code_id' => $this->classId, 'purpose' => 'Practical exam',
            'borrow_date' => now(), 'return_date' => $times['due'], 'status' => $status,
            'created_by' => $this->student->id,
        ]);
        DB::table('borrow_requests')->where('id', $req->id)->update([
            'created_at' => $times['created'], 'approved_at' => $times['approved'] ?? null,
            'released_at' => $times['released'] ?? null, 'picked_up_at' => $times['pickedUp'] ?? null, 'returned_at' => $times['returned'] ?? null,
        ]);
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->itemId, 'name' => $item,
            'quantity' => 2, 'category' => 'Knives', 'inspection_status' => 'good',
        ]);
        return $req->fresh();
    }

    private function report(string $query): array
    {
        return $this->decrypt($this->getJson("/api/reports/analytics?{$query}", $this->auth($this->custodian))->assertStatus(200));
    }

    public function test_step_times_are_positive_and_late_returns_are_counted(): void
    {
        $base = Carbon::now()->subDays(6)->startOfHour();
        $this->request([
            'created' => $base, 'approved' => $base->copy()->addDay(), 'released' => $base->copy()->addDays(2),
            'pickedUp' => $base->copy()->addDays(2)->addHours(6),
            'due' => $base->copy()->addDays(3), 'returned' => $base->copy()->addDays(4),
        ]);
        $from = $base->copy()->subDay()->toDateString();
        $r = $this->report("period=month&from={$from}");

        $t = $r['borrowRequests']['turnaround'];
        $this->assertEquals(24, $t['avgApprovalHours']);
        $this->assertEquals(30, $t['avgReleaseHours'], 'counted to pickup, not to when it was made ready');
        $this->assertEquals(42, $t['avgReturnHours'], 'counted from pickup, not from when it was made ready');

        $byClass = $r['borrowRequests']['byClass'];
        $this->assertSame('CK-101 - A', $byClass[0]['label']);
        $this->assertSame(1, $byClass[0]['late']);
        $this->assertSame(2, $byClass[0]['units']);
    }

    public function test_a_late_return_lowers_trust(): void
    {
        $late = $this->request(['created' => now()->subDays(6), 'due' => now()->subDays(4), 'returned' => now()->subDays(2)]);
        $score = StudentStatisticsService::computeTrustScore(collect([$late]), collect());
        $this->assertGreaterThan(0, $score['breakdown']['lateReturnPenalty']);
    }

    public function test_month_to_date_starts_on_the_first(): void
    {
        $r = $this->report('period=month');
        $this->assertSame(now()->startOfMonth()->toDateString(), Carbon::parse($r['meta']['from'])->toDateString());
    }

    public function test_stock_value_and_unused_items(): void
    {
        DB::table('inventory_items')->insert([
            'name' => 'Zester', 'category' => 'Tools', 'tools_or_equipment' => 'Tools',
            'quantity' => 3, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->request(['created' => now(), 'due' => now()->addDay()], 'borrowed');
        $inv = $this->report('period=month')['inventory'];

        // 10 on the shelf + 2 on loan, at 250 each; the Zester has no price.
        $this->assertEquals(3000, $inv['valuation']['totals']['value']);
        $this->assertSame(1, $inv['valuation']['totals']['priced']);
        $this->assertSame(2, $inv['valuation']['totals']['items']);
        $this->assertSame(['Zester'], array_column($inv['unusedItems'], 'name'));
    }

    public function test_request_list_searches_items_codes_and_dates_on_the_server(): void
    {
        $old = $this->request(['created' => now()->subDays(20), 'due' => now()->subDays(18), 'returned' => now()->subDays(18)], 'returned', 'Mixing Bowl');
        $new = $this->request(['created' => now()->subDay(), 'due' => now(), 'returned' => now()], 'returned', 'Chef Knife');
        $ids = fn (string $q) => collect($this->decrypt(
            $this->getJson("/api/borrow-requests?statuses=returned&limit=10&{$q}", $this->auth($this->custodian))->assertStatus(200)
        )['requests'])->pluck('id')->map(fn ($id) => (string) $id)->all();

        $this->assertSame([(string) $old->id], $ids('search=bowl'));
        $this->assertSame([(string) $new->id], $ids('search=REQ-' . $new->id));
        $this->assertSame([(string) $new->id], $ids('from=' . now()->subDays(3)->toDateString()));
        $this->assertSame([(string) $old->id], $ids('to=' . now()->subDays(10)->toDateString()));
    }

    public function test_user_list_counts_every_role(): void
    {
        $super = User::factory()->create(['role' => 'superadmin', 'is_active' => true]);
        $res = $this->decrypt($this->getJson('/api/users?limit=1', $this->auth($super))->assertStatus(200));
        $this->assertSame(1, $res['roleCounts']['student']);
        $this->assertSame(1, $res['roleCounts']['instructor']);
        $this->assertSame(1, $res['roleCounts']['superadmin']);
        $this->assertCount(1, $res['users']);
    }
}

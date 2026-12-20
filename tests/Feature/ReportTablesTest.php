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
 * The table reports on the redesigned Reports page: borrowing register, out
 * and overdue, damage and replacements, people, and donations.
 */
class ReportTablesTest extends TestCase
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
        $this->student = User::factory()->create(['role' => 'student', 'is_active' => true, 'first_name' => 'Ana', 'last_name' => 'Reyes', 'student_number' => '202399001']);
        $this->instructor = User::factory()->create(['role' => 'instructor', 'is_active' => true, 'first_name' => 'Ina', 'last_name' => 'Cruz']);
        $this->custodian = User::factory()->create(['role' => 'custodian', 'is_active' => true, 'first_name' => 'Carl', 'last_name' => 'Santos']);
        $this->classId = DB::table('class_codes')->insertGetId([
            'code' => 'CK-101', 'course_code' => 'CK 101', 'course_name' => 'Kitchen Basics', 'section' => 'A',
            'academic_year' => '2026-2027', 'semester' => 'First', 'max_enrollment' => 40,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $this->classId, 'user_id' => $this->instructor->id]);
        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now(),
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

    private function fetchReport(string $path, ?User $as = null): array
    {
        $from = now()->subDays(20)->toDateString();
        $sep = str_contains($path, '?') ? '&' : '?';
        return $this->decrypt($this->getJson("/api/reports/{$path}{$sep}period=month&from={$from}", $this->auth($as ?? $this->custodian))->assertStatus(200));
    }

    /** A request that went through every step, with who did each one. */
    private function request(string $status, Carbon $due, ?Carbon $returned = null): BorrowRequest
    {
        $created = now()->subDays(10);
        $req = BorrowRequest::create([
            'student_id' => $this->student->id, 'instructor_id' => $this->instructor->id, 'custodian_id' => $this->custodian->id,
            'class_code_id' => $this->classId, 'purpose' => 'Practical exam',
            'borrow_date' => $created, 'return_date' => $due, 'status' => $status, 'created_by' => $this->student->id,
        ]);
        DB::table('borrow_requests')->where('id', $req->id)->update([
            'created_at' => $created, 'approved_at' => $created->copy()->addHours(2),
            'picked_up_at' => $created->copy()->addDay(), 'returned_at' => $returned,
        ]);
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->itemId, 'name' => 'Chef Knife',
            'quantity' => 2, 'category' => 'Knives', 'inspection_status' => 'good',
        ]);
        $event = fn ($name, User $who, Carbon $at) => DB::table('borrow_request_events')->insert([
            'borrow_request_id' => $req->id, 'event' => $name, 'actor_id' => $who->id,
            'actor_name' => "{$who->first_name} {$who->last_name}", 'actor_role' => $who->role, 'occurred_at' => $at,
        ]);
        $event('approved', $this->instructor, $created->copy()->addHours(2));
        $event('picked_up', $this->custodian, $created->copy()->addDay());
        if ($returned) {
            $event('inspected', $this->custodian, $returned);
        }
        return $req;
    }

    public function test_register_shows_who_approved_handed_over_and_checked(): void
    {
        $this->request('returned', now()->subDays(6), now()->subDays(5));
        $r = $this->fetchReport('register');

        $this->assertSame(1, $r['summary']['requests']);
        $row = $r['rows'][0];
        $this->assertSame('Ana Reyes', $row['borrower']['name']);
        $this->assertSame('202399001', $row['borrower']['number']);
        $this->assertSame('CK 101 - A', $row['borrower']['class']);
        $this->assertSame('Ina Cruz', $row['steps']['approved']['name']);
        $this->assertSame('Carl Santos', $row['steps']['handedOver']['name']);
        $this->assertSame('Carl Santos', $row['steps']['checked']['name']);
        $this->assertSame(1, $row['daysLate']);
        $this->assertSame('Chef Knife', $row['items'][0]['name']);
    }

    public function test_register_search_status_and_walk_ins(): void
    {
        $this->request('borrowed', now()->subDays(2));
        $walkInId = DB::table('walk_in_transactions')->insertGetId([
            'reference' => 'WI-0001', 'student_id' => $this->student->id, 'student_name' => 'Ana Reyes',
            'status' => 'returned', 'borrow_date' => now()->subDays(3), 'return_date' => now()->subDays(2),
            'returned_at' => now()->subDays(2), 'created_by' => $this->custodian->id,
            'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(2),
        ]);
        DB::table('walk_in_transaction_items')->insert([
            'walk_in_transaction_id' => $walkInId, 'item_id' => $this->itemId, 'name' => 'Chef Knife',
            'category' => 'Knives', 'quantity' => 1, 'inspection_status' => 'good',
        ]);

        $all = $this->fetchReport('register');
        $this->assertSame(2, $all['total']);
        $this->assertSame(1, $all['summary']['walkIns']);
        $this->assertSame(1, $all['summary']['overdueNow']);

        $this->assertSame(['overdue'], array_column($this->fetchReport('register?status=overdue')['rows'], 'status'));
        $this->assertSame(['walk_in'], array_column($this->fetchReport('register?kind=walk_in')['rows'], 'kind'));
        $this->assertSame(0, $this->fetchReport('register?search=nobody-matches')['total']);
        $this->assertSame(2, $this->fetchReport('register?search=chef')['total']);
    }

    public function test_outstanding_lists_who_has_equipment_and_late_returns(): void
    {
        $this->request('borrowed', now()->subDays(3));
        $this->request('returned', now()->subDays(8), now()->subDays(6));
        $this->request('returned', now()->subDays(8), now()->subDays(9));

        $r = $this->fetchReport('outstanding');
        $this->assertSame(1, $r['summary']['out']);
        $this->assertSame(1, $r['summary']['overdue']);
        $this->assertSame('overdue', $r['out'][0]['status']);
        $this->assertSame(1, $r['summary']['lateReturns']);
        $this->assertSame(1, $r['summary']['notReturned']);
        $this->assertCount(2, $r['late']);
    }

    public function test_summary_cards_show_the_rows_behind_their_numbers(): void
    {
        $onTime = $this->request('returned', now()->subDays(8), now()->subDays(9));
        $lost = $this->request('missing', now()->subDays(7), now()->subDays(7));
        DB::table('borrow_request_items')->where('borrow_request_id', $lost->id)->update(['missing_quantity' => 1, 'good_quantity' => 1]);
        DB::table('replacement_obligations')->insert([
            'borrow_request_id' => $lost->id, 'student_id' => $this->student->id, 'item_id' => $this->itemId,
            'item_name' => 'Chef Knife', 'quantity' => 1, 'type' => 'missing', 'status' => 'pending',
            'amount' => 3, 'amount_paid' => 0, 'incident_date' => now()->subDays(7), 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $declined = $this->request('rejected', now()->subDays(4));
        DB::table('borrow_requests')->where('id', $declined->id)->update(['picked_up_at' => null]);

        $all = $this->fetchReport('register');
        $this->assertSame(3, $all['summary']['requests']);

        // "Items borrowed": the two that were handed over, and their pieces add up to the card.
        $borrowed = $this->fetchReport('register?focus=borrowed');
        $this->assertSame(2, $borrowed['total']);
        $this->assertSame($all['summary']['unitsBorrowed'], array_sum(array_map(fn ($r) => array_sum(array_column($r['items'], 'quantity')), $borrowed['rows'])));

        // "Returned on time": the returns the percentage is worked out from.
        $this->assertSame($all['summary']['returned'], $this->fetchReport('register?focus=returned')['total']);

        // "Missing items": only the borrowing with a missing piece.
        $missing = $this->fetchReport('register?focus=missing');
        $this->assertSame([(string) $lost->id], array_column($missing['rows'], 'id'));
        $this->assertSame(1, $all['summary']['missingUnits']);

        // "Open replacement cases": the list matches the number.
        $out = $this->fetchReport('outstanding');
        $this->assertSame(1, $out['summary']['openReplacements']);
        $this->assertSame([(string) $lost->id], array_column($out['openCases'], 'id'));
        $this->assertNotContains((string) $onTime->id, array_column($out['openCases'], 'id'));
    }

    public function test_overview_chart_rows_open_the_requests_behind_them(): void
    {
        $a = $this->request('returned', now()->subDays(6), now()->subDays(7));
        $b = $this->request('rejected', now()->subDays(3));
        $c = $this->request('returned', now()->subDays(2), now()->subDays(3));
        // Stored in UTC, counted in Philippine time: 9:15 AM in Manila is 1:15 AM UTC.
        $at = fn ($r, Carbon $when) => DB::table('borrow_requests')->where('id', $r->id)->update(['created_at' => $when->copy()->utc()]);
        $monday9 = now('Asia/Manila')->subDays(14)->startOfWeek()->setTime(9, 15);
        $at($a, $monday9);
        $at($b, $monday9->copy()->addDays(2)->setTime(9, 40));
        $at($c, $monday9->copy()->addDays(2)->setTime(14, 5));
        $from = $monday9->copy()->subDays(2)->toDateString();
        $get = fn (string $q) => $this->decrypt($this->getJson("/api/reports/register?period=month&from={$from}&kind=request&{$q}", $this->auth($this->custodian))->assertStatus(200));
        $ids = fn (array $r) => array_map('intval', array_column($r['rows'], 'id'));

        // Requests per day: one day, then a week.
        $wed = $monday9->copy()->addDays(2)->toDateString();
        $this->assertEqualsCanonicalizing([$b->id, $c->id], $ids($get("day_from={$wed}&day_to={$wed}")));
        $this->assertCount(3, $get('day_from=' . $monday9->toDateString() . '&day_to=' . $monday9->copy()->addDays(6)->toDateString())['rows']);

        // Busiest days and hours: Wednesday (4) at 9.
        $this->assertSame([$b->id], $ids($get('dow=4&hour=9')));

        // Requests by status.
        $this->assertSame([$b->id], $ids($get('status=rejected')));

        // The charts themselves count the same way: Wednesday 9 AM, not 1 AM.
        $chart = $this->decrypt($this->getJson("/api/reports/analytics?period=month&from={$from}", $this->auth($this->custodian))->assertStatus(200));
        $heat = collect($chart['borrowRequests']['peakHeatmap']);
        $this->assertSame(1, $heat->firstWhere(fn ($c) => $c['dayOfWeek'] === 4 && $c['hour'] === 9)['count'] ?? null);
        $this->assertNull($heat->firstWhere(fn ($c) => $c['hour'] === 1));
        $this->assertSame(2, collect($chart['borrowRequests']['requestsOverTime'])->firstWhere('date', $wed)['count'] ?? null);
    }

    public function test_damage_lists_cases_with_the_student(): void
    {
        $req = $this->request('returned', now()->subDays(6), now()->subDays(6));
        DB::table('replacement_obligations')->insert([
            'borrow_request_id' => $req->id, 'student_id' => $this->student->id, 'item_id' => $this->itemId,
            'item_name' => 'Chef Knife', 'quantity' => 1, 'type' => 'damaged', 'status' => 'pending',
            'amount' => 1, 'amount_paid' => 0, 'incident_date' => now()->subDays(6), 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $r = $this->fetchReport('damage');
        $this->assertSame(1, $r['summary']['damaged']);
        $this->assertSame(1, $r['summary']['open']);
        $this->assertSame(1, $r['summary']['unitsOwed']);
        $this->assertSame('Ana Reyes', $r['cases'][0]['student']['name']);
        $this->assertSame('CK 101 - A', $r['cases'][0]['student']['class']);
        $this->assertSame('Chef Knife', $r['topItems'][0]['name']);
    }

    public function test_people_views(): void
    {
        $this->request('returned', now()->subDays(8), now()->subDays(6));

        $students = $this->fetchReport('people?view=students');
        $this->assertSame('Ana Reyes', $students['rows'][0]['name']);
        $this->assertSame(1, $students['rows'][0]['lateReturns']);
        $this->assertArrayHasKey('trustScore', $students['rows'][0]);

        $classes = $this->fetchReport('people?view=classes');
        $this->assertSame('CK 101 - A', $classes['rows'][0]['label']);
        $this->assertSame('Ina Cruz', $classes['rows'][0]['instructors']);

        $instructors = $this->fetchReport('people?view=instructors');
        $this->assertSame('Ina Cruz', $instructors['rows'][0]['name']);
        $this->assertSame(1, $instructors['rows'][0]['approved']);
        $this->assertEquals(2, $instructors['rows'][0]['avgHoursToDecide']);

        $staff = $this->fetchReport('people?view=staff');
        $this->assertSame('Carl Santos', $staff['rows'][0]['name']);
        $this->assertSame(1, $staff['rows'][0]['handedOver']);
        $this->assertSame(1, $staff['rows'][0]['returnsChecked']);
    }

    public function test_instructors_only_see_students_and_classes(): void
    {
        $this->request('returned', now()->subDays(8), now()->subDays(6));
        $this->assertSame('Ana Reyes', $this->fetchReport('people?view=students', $this->instructor)['rows'][0]['name']);
        $from = now()->subDays(20)->toDateString();
        $this->getJson("/api/reports/people?view=staff&from={$from}", $this->auth($this->instructor))->assertStatus(403);
        $this->getJson("/api/reports/register?from={$from}", $this->auth($this->student))->assertStatus(403);
    }

    public function test_donations_list_items_and_deeds(): void
    {
        $deedId = DB::table('donation_deeds')->insertGetId([
            'reference' => 'DEED-2026-0001', 'representative_name' => 'Maria Solano', 'program' => 'BSHM',
            'date_donated' => now()->subDays(3)->toDateString(), 'declared_total' => 500, 'files' => '[]',
            'encoded_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('donations')->insert([
            'receipt_number' => 'DEED-2026-0001-01', 'donor_name' => 'Maria Solano', 'item_name' => 'Chef Knife',
            'quantity' => 2, 'unit' => 'pcs', 'unit_cost' => 250, 'date' => now()->subDays(3), 'purpose' => 'Lab use',
            'inventory_action' => 'add_to_existing', 'inventory_item_id' => $this->itemId, 'deed_id' => $deedId,
            'deed_status' => 'pending', 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $r = $this->fetchReport('donations');
        $this->assertSame(1, $r['summary']['donations']);
        $this->assertEquals(500, $r['summary']['value']);
        $this->assertSame(1, $r['summary']['unsigned']);
        $this->assertSame('DEED-2026-0001', $r['items'][0]['deed']);
        $this->assertSame('existing', $r['items'][0]['addedTo']);
        $this->assertSame('Maria Solano', $r['deeds'][0]['representative']);
        $this->assertSame(1, $r['deeds'][0]['items']);
        $this->assertFalse($r['deeds'][0]['signed']);
    }
}

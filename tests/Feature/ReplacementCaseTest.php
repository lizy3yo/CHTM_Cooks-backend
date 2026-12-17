<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\InventoryItem;
use App\Models\Notification;
use App\Models\ReplacementObligation;
use App\Models\ReplacementObligationEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Replacement cases: 1:3 by default, the equipment's price kept on the case,
 * any staff on the class can change the ratio or price (saved with who and
 * why) or ping the student, and pieces received are logged like a deed of
 * donation: reference, price a piece and total value.
 */
class ReplacementCaseTest extends TestCase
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
            'quantity' => 10, 'unit_price' => 180, 'created_by' => $this->custodian->id,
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
        if (!isset($data['payload'])) return $data;
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $plain = openssl_decrypt(
            base64_decode($data['payload']), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
            base64_decode($data['iv']), base64_decode($data['tag'])
        );
        return json_decode($plain, true);
    }

    private function encrypt(array $body): array
    {
        $key = base64_decode(env('API_ENCRYPTION_KEY', 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE='));
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode((object) $body), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        return ['payload' => base64_encode($cipher), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'timestamp' => time()];
    }

    private function send(string $method, string $url, array $body, User $as)
    {
        return $this->json($method, $url, $this->encrypt($body), $this->auth($as));
    }

    /** A returned request with one Chef Knife damaged: opens a case. */
    private function openCase(?int $classCodeId = null): ReplacementObligation
    {
        $req = BorrowRequest::create([
            'student_id' => $this->student->id,
            'instructor_id' => $classCodeId ? null : $this->instructor->id,
            'class_code_id' => $classCodeId ?? $this->classCodeId,
            'purpose' => 'Practical exam',
            'borrow_date' => Carbon::tomorrow(),
            'return_date' => Carbon::now()->addDays(3),
            'status' => 'borrowed',
            'created_by' => $this->student->id,
        ]);
        DB::table('borrow_request_items')->insert([
            'borrow_request_id' => $req->id, 'item_id' => $this->itemId,
            'name' => 'Chef Knife', 'quantity' => 2, 'category' => 'Knives',
        ]);
        $this->send('POST', "/api/borrow-requests/{$req->id}/inspect-items", [
            'items' => [['itemId' => $this->itemId, 'status' => 'damaged', 'damagedQuantity' => 1, 'missingQuantity' => 0]],
        ], $this->custodian)->assertStatus(200);

        return ReplacementObligation::where('borrow_request_id', $req->id)->firstOrFail();
    }

    public function test_a_new_case_asks_for_three_and_keeps_the_price(): void
    {
        $ob = $this->openCase();

        $this->assertSame(1, $ob->quantity);
        $this->assertSame(3, $ob->ratio);
        $this->assertSame(3, $ob->amount);
        $this->assertEquals(180.0, $ob->unit_price);

        $opened = ReplacementObligationEvent::where('obligation_id', $ob->id)->where('type', 'opened')->first();
        $this->assertNotNull($opened);
        $this->assertSame($this->custodian->id, $opened->actor_id);
        $this->assertSame('custodian', $opened->actor_role);

        $case = $this->decrypt($this->getJson("/api/replacement-obligations/{$ob->id}", $this->auth($this->student)))['obligation'];
        $this->assertSame(3, $case['ratio']);
        $this->assertEquals(540, $case['totalValue']);
        $this->assertSame('CK101 - A', $case['className']);
        $this->assertNotEmpty($case['instructorName']);
        $this->assertCount(1, $case['events']);
    }

    public function test_any_staff_on_the_class_changes_the_ratio_with_a_reason(): void
    {
        $ob = $this->openCase();

        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 2, 'reason' => 'Knife costs more'], $this->student)->assertStatus(403);
        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 2], $this->instructor)->assertStatus(400);

        $res = $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 2, 'reason' => 'Knife costs more'], $this->instructor);
        $res->assertStatus(200);
        $this->assertSame(2, $this->decrypt($res)['obligation']['amount']);

        $ob->refresh();
        $this->assertSame(2, $ob->ratio);
        $this->assertSame(2, $ob->amount);

        $event = ReplacementObligationEvent::where('obligation_id', $ob->id)->where('type', 'ratio')->firstOrFail();
        $this->assertSame('3', $event->old_value);
        $this->assertSame('2', $event->new_value);
        $this->assertSame($this->instructor->id, $event->actor_id);
        $this->assertSame('instructor', $event->actor_role);
        $this->assertSame('Knife costs more', $event->note);

        // The custodian and admin can change it too.
        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 4, 'reason' => 'Lab rule'], $this->custodian)->assertStatus(200);
        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 3, 'reason' => 'Back to default'], $this->user('admin'))->assertStatus(200);
        $this->assertSame(3, ReplacementObligationEvent::where('obligation_id', $ob->id)->where('type', 'ratio')->count());
    }

    public function test_an_instructor_cannot_change_another_class_and_sees_only_their_own(): void
    {
        $otherClass = DB::table('class_codes')->insertGetId([
            'code' => 'BR-201', 'course_code' => 'BR201', 'course_name' => 'Bar Operations',
            'section' => 'B', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $mine = $this->openCase();
        $theirs = $this->openCase($otherClass);

        $this->send('PATCH', "/api/replacement-obligations/{$theirs->id}/ratio", ['ratio' => 1, 'reason' => 'Not mine'], $this->instructor)->assertStatus(403);
        $this->send('POST', "/api/replacement-obligations/{$theirs->id}/ping", ['message' => 'Please bring it'], $this->instructor)->assertStatus(403);

        $ids = collect($this->decrypt($this->getJson('/api/replacement-obligations', $this->auth($this->instructor)))['obligations'])->pluck('id')->all();
        $this->assertSame([(string) $mine->id], $ids);
    }

    public function test_the_ratio_cannot_drop_below_what_was_received(): void
    {
        $ob = $this->openCase();
        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", ['resolutionType' => 'replacement', 'amountPaid' => 2], $this->custodian)->assertStatus(200);

        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 1, 'reason' => 'Too many'], $this->custodian)->assertStatus(400);
        $this->assertSame(3, $ob->fresh()->ratio);
    }

    public function test_price_change_is_saved_with_who_and_why(): void
    {
        $ob = $this->openCase();

        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/price", ['unitPrice' => 250, 'reason' => 'Store price went up'], $this->instructor)->assertStatus(200);

        $this->assertEquals(250.0, $ob->fresh()->unit_price);
        $event = ReplacementObligationEvent::where('obligation_id', $ob->id)->where('type', 'price')->firstOrFail();
        $this->assertEquals(180, (float) $event->old_value);
        $this->assertEquals(750, $event->total_value);
        $this->assertSame('Store price went up', $event->note);
    }

    public function test_ping_notifies_the_student_and_is_logged(): void
    {
        $ob = $this->openCase();

        $this->send('POST', "/api/replacement-obligations/{$ob->id}/ping", ['message' => 'Please bring 3 chef knives by Monday.'], $this->instructor)->assertStatus(200);

        $note = Notification::where('user_id', $this->student->id)->where('type', 'borrow_request_reminder')->latest('id')->firstOrFail();
        $this->assertSame('Please bring 3 chef knives by Monday.', $note->message);

        $case = $this->decrypt($this->getJson("/api/replacement-obligations/{$ob->id}", $this->auth($this->custodian)))['obligation'];
        $this->assertSame(1, $case['pingCount']);
        $this->assertSame('ping', $case['events'][0]['type']);
        $this->assertSame('instructor', $case['events'][0]['actorRole']);
    }

    public function test_pieces_received_are_logged_with_price_total_and_reference(): void
    {
        $ob = $this->openCase();
        $before = (int) InventoryItem::find($this->itemId)->quantity;
        // Photos must come from our own Cloudinary account.
        config(['services.cloudinary.cloud_name' => 'demo']);

        // Instructors follow up but do not take pieces in.
        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", ['resolutionType' => 'replacement', 'amountPaid' => 1], $this->instructor)->assertStatus(403);

        $res = $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", [
            'resolutionType' => 'replacement', 'amountPaid' => 1, 'resolutionNotes' => 'New, same size',
            'photoUrl' => 'https://res.cloudinary.com/demo/image/upload/knife.jpg',
        ], $this->custodian);
        $res->assertStatus(200);
        $this->assertMatchesRegularExpression('/^RPL-\d{4}-0001$/', $this->decrypt($res)['reference']);

        $event = ReplacementObligationEvent::where('obligation_id', $ob->id)->where('type', 'received')->firstOrFail();
        $this->assertSame(1, $event->quantity);
        $this->assertEquals(180, $event->unit_price);
        $this->assertEquals(180, $event->total_value);
        $this->assertSame('New, same size', $event->note);
        $this->assertNotEmpty($event->photo_url);
        $this->assertSame($before + 1, (int) InventoryItem::find($this->itemId)->quantity);

        // Admin can take the rest in; the second receipt gets the next number.
        $res = $this->send('PATCH', "/api/replacement-obligations/{$ob->id}", ['resolutionType' => 'replacement', 'amountPaid' => 2], $this->user('admin'));
        $res->assertStatus(200);
        $this->assertStringEndsWith('-0002', $this->decrypt($res)['reference']);
        $this->assertSame('replaced', $ob->fresh()->status);
    }

    public function test_damage_report_lists_ratio_instructor_and_changes(): void
    {
        $ob = $this->openCase();
        $this->send('PATCH', "/api/replacement-obligations/{$ob->id}/ratio", ['ratio' => 2, 'reason' => 'Knife costs more'], $this->instructor)->assertStatus(200);

        $from = Carbon::now()->subDay()->toDateString();
        $to = Carbon::now()->addDay()->toDateString();
        $report = $this->decrypt($this->getJson("/api/reports/damage?from={$from}&to={$to}", $this->auth($this->custodian)));

        $case = $report['cases'][0];
        $this->assertSame(1, $case['lost']);
        $this->assertSame(2, $case['ratio']);
        $this->assertNotEmpty($case['instructor']);
        $this->assertSame(1, $report['summary']['changes']);
        $this->assertSame('instructor', $report['changes'][0]['actorRole']);
        $this->assertSame('3', $report['changes'][0]['oldValue']);
    }
}

<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\BorrowRequest;
use App\Models\User;
use App\Services\BorrowRequestExpiry;
use App\Services\EmailService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * What typed text may do in an email, which classes take requests, and that a
 * repeated or simultaneous step is done (and announced) once.
 */
class RequestSafetyTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=';

    private int $classId;
    private int $itemId;
    private User $student;
    private User $instructor;
    private User $custodian;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            putenv('API_ENCRYPTION_KEY=' . self::KEY);
        }
        [$this->student, $this->instructor, $this->custodian] = array_map(
            fn ($role) => User::factory()->create(['role' => $role, 'is_active' => true]),
            ['student', 'instructor', 'custodian']
        );
        $this->classId = DB::table('class_codes')->insertGetId([
            'code' => 'CK-101', 'course_code' => 'CK101', 'course_name' => 'Kitchen Basics',
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $this->classId, 'user_id' => $this->instructor->id]);
        DB::table('class_code_student')->insert(['class_code_id' => $this->classId, 'user_id' => $this->student->id]);
        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Tools', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $this->custodian->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Sends a body encrypted the way the web server does. */
    private function send(User $user, string $uri, array $body = [])
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode($body ?: ['_' => 1]), 'aes-256-gcm', base64_decode(env('API_ENCRYPTION_KEY', self::KEY)), OPENSSL_RAW_DATA, $iv, $tag);

        return $this->withHeaders(['Authorization' => 'Bearer ' . JwtHelper::sign(['userId' => $user->id], env('JWT_SECRET'))])
            ->postJson($uri, [
                'payload' => base64_encode($cipher), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'timestamp' => time(),
            ]);
    }

    private function book()
    {
        $day = Carbon::today('Asia/Manila')->addDays(2)->toDateString();

        return $this->send($this->student, '/api/borrow-requests', [
            'classCodeId' => $this->classId, 'purpose' => 'Lab', 'borrowDate' => "{$day}T09:00", 'returnDate' => "{$day}T12:00",
            'items' => [['itemId' => $this->itemId, 'quantity' => 1]],
        ]);
    }

    private function request(string $status, array $extra = []): BorrowRequest
    {
        return BorrowRequest::create($extra + [
            'student_id' => $this->student->id, 'instructor_id' => $this->instructor->id, 'class_code_id' => $this->classId,
            'purpose' => 'Lab', 'borrow_date' => now()->addDays(2), 'return_date' => now()->addDays(2)->addHours(3),
            'status' => $status, 'created_by' => $this->student->id,
        ]);
    }

    public function test_typed_text_in_an_email_is_never_html(): void
    {
        EmailService::sendBorrowRequestLifecycleEmail([
            'to' => 'teacher@example.test', 'firstName' => '<b>Ann</b>', 'title' => 'Appeal <i>sent</i>', 'summary' => 'S & T',
            'requestCode' => 'REQ-1', 'statusLabel' => 'Appeal', 'roleLabel' => 'Instructor Portal', 'ctaPath' => '/instructor/requests',
            'items' => ['Pan <script>x</script> (x1)'],
            'notes' => "Please <a href=\"http://evil.test\">sign in</a>\nThank you",
        ]);

        $message = Mail::mailer()->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        $html = $message->getHtmlBody();
        foreach (['<a href="http://evil.test"', '<script>', '<b>Ann</b>', '<i>sent</i>'] as $markup) {
            $this->assertStringNotContainsString($markup, $html);
        }
        $this->assertStringContainsString('&lt;a href=&quot;http://evil.test&quot;&gt;sign in&lt;/a&gt;<br />', $html);
        $this->assertStringContainsString('S &amp; T', $html);
        $this->assertSame('CHTM Cooks Update: Appeal <i>sent</i>', $message->getSubject(), 'A subject is plain text already.');
    }

    public function test_a_closed_or_archived_class_takes_no_requests(): void
    {
        foreach (['is_active' => false, 'is_archived' => true] as $column => $value) {
            DB::table('class_codes')->where('id', $this->classId)->update(['is_active' => true, 'is_archived' => false]);
            DB::table('class_codes')->where('id', $this->classId)->update([$column => $value]);
            $this->book()->assertStatus(403);
        }
        $this->assertSame(0, BorrowRequest::count());

        DB::table('class_codes')->where('id', $this->classId)->update(['is_active' => true, 'is_archived' => false]);
        $this->book()->assertStatus(201);
        $this->book()->assertStatus(403);
        $this->assertSame(1, BorrowRequest::count());
    }

    public function test_repeating_a_step_is_refused_and_announced_once(): void
    {
        $req = $this->request('approved_instructor');
        $this->send($this->custodian, "/api/borrow-requests/{$req->id}/release")->assertStatus(200);
        $this->send($this->custodian, "/api/borrow-requests/{$req->id}/release")->assertStatus(409);
        $this->assertSame($this->custodian->id, (int) $req->fresh()->custodian_id);
        $this->assertSame(1, $this->told($req));

        $this->send($this->instructor, "/api/borrow-requests/{$req->id}/reject", ['reason' => 'No class'])->assertStatus(200);
        $this->send($this->instructor, "/api/borrow-requests/{$req->id}/reject", ['reason' => 'Again'])->assertStatus(409);
        $this->assertSame('No class', $req->fresh()->reject_reason);
        $this->send($this->student, "/api/borrow-requests/{$req->id}/appeal", ['reason' => 'Please'])->assertStatus(200);
        $this->send($this->student, "/api/borrow-requests/{$req->id}/appeal", ['reason' => 'Please'])->assertStatus(409);
        $this->assertSame(1, (int) $req->fresh()->appeal_count);
        $this->assertSame(3, $this->told($req));
    }

    public function test_a_request_another_sweep_already_expired_is_left_alone(): void
    {
        $req = $this->request('ready_for_pickup', ['borrow_date' => now()->subDays(2), 'return_date' => now()->subDays(2)]);

        // Another worker closes the request after this sweep has listed it.
        $raced = false;
        DB::listen(function ($query) use ($req, &$raced) {
            if (!$raced && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'borrow_request_items')) {
                $raced = true;
                DB::table('borrow_requests')->where('id', $req->id)->update(['status' => 'expired', 'expired_at' => now()]);
            }
        });
        BorrowRequestExpiry::sweep();

        $this->assertTrue($raced);
        $this->assertSame(0, $this->told($req));
    }

    public function test_an_uncollected_request_expires_with_one_notice(): void
    {
        $req = $this->request('approved_instructor', ['borrow_date' => now()->subDays(2), 'return_date' => now()->subDays(2)]);
        BorrowRequestExpiry::sweep();
        BorrowRequestExpiry::sweep();
        $this->assertSame('expired', $req->fresh()->status);
        $this->assertNotNull($req->fresh()->expired_at);
        $this->assertSame(1, $this->told($req));
    }

    private function told(BorrowRequest $req): int
    {
        return DB::table('notifications')->where('borrow_request_id', $req->id)->where('user_id', $this->student->id)->count();
    }
}

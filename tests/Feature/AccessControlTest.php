<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Who may see and change what: support tickets, the people directory, class
 * rosters, walk-ins, request creation, donations, profile photos, passwords
 * and stored image URLs.
 */
class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    private int $classCodeId;
    private int $otherClassId;
    private int $itemId;
    private User $student;
    private User $otherStudent;
    private User $instructor;
    private User $custodian;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            config(['app.api_encryption_key' => 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=']);
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        // No real Cloudinary or AI calls from tests.
        config([
            'services.cloudinary.cloud_name' => 'testcloud',
            'services.cloudinary.api_key' => null,
            'services.cloudinary.api_secret' => null,
            'services.cloudinary.folder' => 'chtm_cooks',
        ]);
        Http::fake();

        $this->student = $this->user('student');
        $this->otherStudent = $this->user('student');
        $this->instructor = $this->user('instructor');
        $this->custodian = $this->user('custodian');

        $this->classCodeId = $this->classCode('CK-101', $this->instructor);
        $this->otherClassId = $this->classCode('CK-202', $this->user('instructor'));
        DB::table('class_code_student')->insert([
            ['class_code_id' => $this->classCodeId, 'user_id' => $this->student->id],
            ['class_code_id' => $this->otherClassId, 'user_id' => $this->otherStudent->id],
        ]);

        $this->itemId = DB::table('inventory_items')->insertGetId([
            'name' => 'Chef Knife', 'category' => 'Knives', 'tools_or_equipment' => 'Tools',
            'quantity' => 10, 'created_by' => $this->custodian->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $role, array $attrs = []): User
    {
        return User::factory()->create(array_merge(['role' => $role, 'is_active' => true], $attrs));
    }

    private function classCode(string $code, User $instructor): int
    {
        $id = DB::table('class_codes')->insertGetId([
            'code' => $code, 'course_code' => str_replace('-', '', $code), 'course_name' => 'Kitchen ' . $code,
            'section' => 'A', 'academic_year' => '2026-2027', 'semester' => 'First',
            'max_enrollment' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('class_code_instructor')->insert(['class_code_id' => $id, 'user_id' => $instructor->id]);
        return $id;
    }

    private function auth(User $user, array $claims = []): array
    {
        $secret = env('JWT_SECRET', 'test-secret-key-that-is-long-enough-for-jwt');
        return ['Authorization' => 'Bearer ' . JwtHelper::sign(array_merge(['userId' => $user->id], $claims), $secret)];
    }

    private function decrypt($response): array
    {
        $data = $response->json();
        if (!isset($data['payload'])) {
            return $data ?? [];
        }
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
        return [
            'payload' => base64_encode($cipher),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
            'timestamp' => time(),
        ];
    }

    private function walkIn(string $reference, ?string $classCode, User $creator): void
    {
        $id = DB::table('walk_in_transactions')->insertGetId([
            'reference' => $reference, 'student_name' => 'Walk ' . $reference, 'email' => strtolower($reference) . '@example.com',
            'class_code' => $classCode, 'status' => 'borrowed', 'borrow_date' => now(), 'return_date' => now()->addDay(),
            'created_by' => $creator->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('walk_in_transaction_items')->insert([
            'walk_in_transaction_id' => $id, 'item_id' => $this->itemId, 'name' => 'Chef Knife', 'quantity' => 1,
        ]);
    }

    public function test_ai_reply_is_only_for_the_ticket_owner_or_superadmin(): void
    {
        $ticketId = DB::table('support_tickets')->insertGetId([
            'student_id' => $this->student->id, 'owner_role' => 'student', 'subject' => 'Help',
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('support_ticket_messages')->insert([
            'support_ticket_id' => $ticketId, 'sender' => 'student', 'sender_id' => $this->student->id,
            'sender_name' => 'S', 'body' => 'How do I borrow?', 'sent_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ([$this->otherStudent, $this->instructor, $this->custodian] as $stranger) {
            $this->postJson('/api/support/ai-reply', $this->encrypt(['ticketId' => $ticketId]), $this->auth($stranger))
                ->assertStatus(403);
        }
        $this->assertSame(1, DB::table('support_ticket_messages')->where('support_ticket_id', $ticketId)->count());
    }

    public function test_instructor_sees_only_students_of_their_own_classes(): void
    {
        $admin = $this->user('admin');
        $ids = collect($this->decrypt($this->getJson('/api/users?limit=100', $this->auth($this->instructor)))['users'])
            ->pluck('id')->all();
        $this->assertSame([(string) $this->student->id], $ids);

        $this->getJson('/api/users/' . $this->student->id, $this->auth($this->instructor))->assertOk();
        $this->getJson('/api/users/' . $this->otherStudent->id, $this->auth($this->instructor))->assertNotFound();
        $this->getJson('/api/users/' . $admin->id, $this->auth($this->instructor))->assertNotFound();

        $one = $this->decrypt($this->getJson('/api/users/' . $this->student->id, $this->auth($this->instructor)))['user'];
        $this->assertArrayNotHasKey('lastLogin', $one);
        $this->assertArrayNotHasKey('mustChangePassword', $one);
    }

    public function test_custodian_directory_has_no_admins(): void
    {
        $admin = $this->user('admin');
        $super = $this->user('superadmin');
        $users = collect($this->decrypt($this->getJson('/api/users?limit=100', $this->auth($this->custodian)))['users']);

        $this->assertNotContains((string) $admin->id, $users->pluck('id')->all());
        $this->assertContains((string) $super->id, $users->pluck('id')->all()); // walk-in requester picker
        $this->assertContains((string) $this->otherStudent->id, $users->pluck('id')->all());
        $this->getJson('/api/users/' . $admin->id, $this->auth($this->custodian))->assertNotFound();

        // Admins still see everyone, with account details.
        $all = collect($this->decrypt($this->getJson('/api/users?limit=100', $this->auth($admin)))['users']);
        $this->assertContains((string) $admin->id, $all->pluck('id')->all());
        $this->assertArrayHasKey('lastLogin', $all->first());
    }

    public function test_class_roster_only_for_the_classes_an_instructor_teaches(): void
    {
        $this->getJson("/api/class-codes/{$this->classCodeId}?populate=true", $this->auth($this->instructor))->assertOk();
        $this->getJson("/api/class-codes/{$this->otherClassId}?populate=true", $this->auth($this->instructor))->assertForbidden();
        $this->getJson("/api/class-codes/{$this->otherClassId}?populate=true", $this->auth($this->custodian))->assertForbidden();
        $this->getJson("/api/class-codes/{$this->otherClassId}", $this->auth($this->instructor))->assertOk();
    }

    public function test_students_never_get_classmates_from_my_classes(): void
    {
        DB::table('class_code_student')->insert(['class_code_id' => $this->classCodeId, 'user_id' => $this->otherStudent->id]);

        $classes = $this->decrypt($this->getJson('/api/class-codes/my-classes?populate=true', $this->auth($this->student)))['classCodes'];
        $this->assertCount(1, $classes);
        $this->assertArrayNotHasKey('students', $classes[0]);
        $this->assertArrayNotHasKey('instructors', $classes[0]);
        $this->assertSame([(string) $this->student->id], $classes[0]['studentIds']);
    }

    public function test_instructor_sees_only_walk_ins_of_their_classes(): void
    {
        $this->walkIn('W-MINE01', 'CK-101', $this->custodian);
        $this->walkIn('W-OTHER1', 'CK-202', $this->custodian);
        $this->walkIn('W-GUEST1', 'N/A (Guest)', $this->custodian);
        $this->walkIn('W-OWN001', null, $this->instructor);

        $refs = fn (User $u) => collect($this->decrypt($this->getJson('/api/walk-in-transactions', $this->auth($u)))['walkIns'])
            ->pluck('id')->sort()->values()->all();
        $this->assertSame(['W-MINE01', 'W-OWN001'], $refs($this->instructor));
        $this->assertCount(4, $refs($this->custodian));

        $borrowerRefs = fn (User $u) => collect($this->decrypt($this->getJson('/api/inventory/borrowers', $this->auth($u)))['borrowers'])
            ->pluck('reference')->filter()->sort()->values()->all();
        $this->assertSame(['W-MINE01', 'W-OWN001'], $borrowerRefs($this->instructor));
        $this->assertCount(4, $borrowerRefs($this->custodian));
    }

    public function test_only_enrolled_students_create_borrow_requests(): void
    {
        $body = fn (int $classId) => $this->encrypt([
            'classCodeId' => $classId,
            'purpose' => 'Practical exam',
            'borrowDate' => now('Asia/Manila')->addDays(3)->toDateString(),
            'returnDate' => now('Asia/Manila')->addDays(4)->toDateString(),
            'items' => [['itemId' => $this->itemId, 'quantity' => 1]],
        ]);

        $this->postJson('/api/borrow-requests', $body($this->classCodeId), $this->auth($this->instructor))->assertForbidden();
        $this->postJson('/api/borrow-requests', $body($this->classCodeId), $this->auth($this->custodian))->assertForbidden();
        $this->postJson('/api/borrow-requests', $body($this->otherClassId), $this->auth($this->student))->assertForbidden();
        $this->assertSame(0, DB::table('borrow_requests')->count());
    }

    public function test_instructors_cannot_manage_donations_or_reconcile_cases(): void
    {
        $this->postJson('/api/donations', $this->encrypt(['itemName' => 'Pan', 'quantity' => 1]), $this->auth($this->instructor))
            ->assertForbidden();
        $this->postJson('/api/replacement-obligations/reconcile', $this->encrypt([]), $this->auth($this->instructor))->assertForbidden();
        $this->postJson('/api/replacement-obligations/reconcile', $this->encrypt([]), $this->auth($this->student))->assertForbidden();
        $this->postJson('/api/replacement-obligations/reconcile', $this->encrypt([]), $this->auth($this->custodian))->assertOk();
    }

    public function test_profile_photo_must_be_in_the_users_own_folder(): void
    {
        $prefix = "chtm_cooks/profiles/{$this->student->id}/";
        $url = fn (string $id) => "https://res.cloudinary.com/testcloud/image/upload/v1/{$id}.jpg";
        $send = fn (array $body) => $this->postJson('/api/auth/profile/photo', $this->encrypt($body), $this->auth($this->student));

        // Someone else's folder, the old flat folder, another account and a mismatched URL are refused.
        $send(['profile_photo_url' => $url("chtm_cooks/profiles/{$this->otherStudent->id}/a"), 'profile_photo_public_id' => "chtm_cooks/profiles/{$this->otherStudent->id}/a"])->assertStatus(400);
        $send(['profile_photo_url' => $url('chtm_cooks/abc'), 'profile_photo_public_id' => 'chtm_cooks/abc'])->assertStatus(400);
        $send(['profile_photo_url' => "https://res.cloudinary.com/evil/image/upload/v1/{$prefix}a.jpg", 'profile_photo_public_id' => $prefix . 'a'])->assertStatus(400);
        $send(['profile_photo_url' => $url($prefix . 'b'), 'profile_photo_public_id' => $prefix . 'a'])->assertStatus(400);
        $send(['profile_photo_url' => $url($prefix . '../x'), 'profile_photo_public_id' => $prefix . '../x'])->assertStatus(400);

        $send(['profile_photo_url' => $url($prefix . 'a'), 'profile_photo_public_id' => $prefix . 'a'])->assertOk();
        $this->assertSame($prefix . 'a', $this->student->fresh()->profile_photo_public_id);

        // An old flat-folder photo is cleared without touching storage.
        $this->student->forceFill(['profile_photo_public_id' => 'chtm_cooks/legacy', 'profile_photo_url' => $url('chtm_cooks/legacy')])->save();
        $this->deleteJson('/api/auth/profile/photo', $this->encrypt([]), $this->auth($this->student))->assertOk();
        $this->assertNull($this->student->fresh()->profile_photo_public_id);
    }

    public function test_password_change_signs_out_other_devices(): void
    {
        $this->student->forceFill(['password' => Hash::make('Old-pass1!')])->save();
        foreach (['current', 'other'] as $sid) {
            DB::table('user_sessions')->insert([
                'id' => $sid, 'user_id' => $this->student->id, 'remember' => false,
                'created_at' => now(), 'last_activity_at' => now(),
            ]);
        }
        DB::table('remember_tokens')->insert([
            'user_id' => $this->student->id, 'token_hash' => 'h', 'selector' => 's',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->patchJson('/api/auth/profile/password', $this->encrypt([
            'currentPassword' => 'Old-pass1!', 'newPassword' => 'New-pass2!',
        ]), $this->auth($this->student, ['sid' => 'current']))->assertOk();

        $this->assertNull(DB::table('user_sessions')->where('id', 'current')->value('revoked_at'));
        $this->assertNotNull(DB::table('user_sessions')->where('id', 'other')->value('revoked_at'));
        $this->assertSame(0, DB::table('remember_tokens')->where('user_id', $this->student->id)->count());
    }

    public function test_new_accounts_need_a_strong_password_and_must_change_it(): void
    {
        $super = $this->user('superadmin');
        $body = fn (string $password) => $this->encrypt([
            'email' => 'new.person@example.com', 'password' => $password, 'role' => 'student',
            'firstName' => 'New', 'lastName' => 'Person',
        ]);

        $this->postJson('/api/users', $body('password'), $this->auth($super))->assertStatus(400);
        $this->postJson('/api/users', $body('Str0ng-pass!'), $this->auth($super))->assertCreated();
        $this->assertTrue((bool) User::where('email', 'new.person@example.com')->value('must_change_password'));
    }

    public function test_stored_pictures_must_be_our_cloudinary_https_urls(): void
    {
        $create = fn (string $picture) => $this->postJson('/api/inventory/categories', $this->encrypt([
            'name' => 'Cat ' . md5($picture), 'picture' => $picture,
        ]), $this->auth($this->custodian));

        $create('javascript:alert(1)')->assertStatus(400);
        $create('http://res.cloudinary.com/testcloud/image/upload/a.jpg')->assertStatus(400);
        $create('https://evil.example.com/a.jpg')->assertStatus(400);
        $create('https://res.cloudinary.com/othercloud/image/upload/a.jpg')->assertStatus(400);
        $this->assertContains($create('https://res.cloudinary.com/testcloud/image/upload/v1/chtm_cooks/a.jpg')->status(), [200, 201]);
    }
}

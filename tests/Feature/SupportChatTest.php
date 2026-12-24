<?php

namespace Tests\Feature;

use App\Helpers\JwtHelper;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The Help page chat: ARIA's answer comes back at once, and "Message a person" waits for a person. */
class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private User $student;

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            putenv('API_ENCRYPTION_KEY=Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=');
        }
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'From 8 AM to 5 PM.']]]]]])]);
        $base = ['password' => Hash::make('Passw0rd!'), 'is_active' => true, 'email_verified' => true, 'first_name' => 'Test', 'last_name' => 'User'];
        User::create($base + ['email' => 'desk@test.local', 'role' => 'superadmin']);
        $this->student = User::create($base + ['email' => 'pupil@test.local', 'role' => 'student']);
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

    private function post2(string $uri, array $body): array
    {
        return $this->decrypt($this->postJson($uri, $this->encrypt($body), $this->auth($this->student)));
    }

    public function test_the_answer_from_aria_is_in_the_reply(): void
    {
        $ticket = $this->post2('/api/support', ['subject' => 'Hours', 'message' => 'When is the lab open?']);
        $res = $this->post2('/api/support/ai-reply', ['ticketId' => (int) $ticket['id']]);

        $this->assertCount(2, $res['ticket']['messages']);
        $this->assertSame('ARIA', $res['ticket']['messages'][1]['senderName']);
    }

    public function test_message_a_person_gets_no_answer_from_aria(): void
    {
        $ticket = $this->post2('/api/support', ['subject' => 'Direct support request', 'message' => 'I would like to speak with a support agent directly.']);
        $res = $this->post2('/api/support/ai-reply', ['ticketId' => (int) $ticket['id']]);

        $this->assertCount(1, $res['ticket']['messages']);
    }
}

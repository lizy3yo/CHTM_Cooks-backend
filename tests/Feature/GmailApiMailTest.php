<?php

namespace Tests\Feature;

use App\Mail\GmailApiTransport;
use App\Services\EmailService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** MAIL_MAILER=gmail sends through the Gmail API. Nothing leaves the test. */
class GmailApiMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config([
            'mail.default' => 'gmail',
            'mail.from' => ['address' => 'lab@example.com', 'name' => 'CHTM Cooks'],
            'services.gmail' => ['client_id' => 'id', 'client_secret' => 'secret', 'refresh_token' => 'refresh'],
        ]);
    }

    private function send(): bool
    {
        return EmailService::sendSignInCodeEmail('student@example.com', 'Ana', '123456', 10);
    }

    private static function token(string $token = 'access-1')
    {
        return Http::response(['access_token' => $token, 'expires_in' => 3599]);
    }

    public function test_an_email_is_sent_as_the_connected_account(): void
    {
        Http::fake([
            GmailApiTransport::TOKEN_URL => self::token(),
            GmailApiTransport::SEND_URL => Http::response(['id' => 'm1']),
        ]);

        $this->assertTrue($this->send());

        Http::assertSent(fn (Request $r) => $r->url() === GmailApiTransport::TOKEN_URL
            && $r['refresh_token'] === 'refresh' && $r['grant_type'] === 'refresh_token');
        Http::assertSent(fn (Request $r) => $r->url() === GmailApiTransport::SEND_URL
            && $r->hasHeader('Authorization', 'Bearer access-1')
            && $r->hasHeader('Content-Type', 'message/rfc822')
            && str_contains($r->body(), 'From: CHTM Cooks <lab@example.com>')
            && str_contains($r->body(), 'To: student@example.com')
            && str_contains($r->body(), 'Subject: 123456 is your CHTM Cooks sign-in code'));
    }

    public function test_the_access_token_is_reused_and_never_stored_in_plain_text(): void
    {
        Http::fake([
            GmailApiTransport::TOKEN_URL => self::token(),
            GmailApiTransport::SEND_URL => Http::response(['id' => 'm1']),
        ]);

        $this->assertTrue($this->send());
        $this->assertTrue($this->send());

        Http::assertSentCount(3); // one token, two emails
        $saved = Cache::get('gmail-api-token:' . hash('sha256', 'id|refresh'));
        $this->assertNotEmpty($saved);
        $this->assertStringNotContainsString('access-1', $saved);
    }

    public function test_a_revoked_access_token_is_replaced_once(): void
    {
        Http::fake([
            GmailApiTransport::TOKEN_URL => Http::sequence()
                ->push(['access_token' => 'old', 'expires_in' => 3599])
                ->push(['access_token' => 'new', 'expires_in' => 3599]),
            GmailApiTransport::SEND_URL => Http::sequence()
                ->push(['error' => ['message' => 'Invalid Credentials']], 401)
                ->push(['id' => 'm1']),
        ]);

        $this->assertTrue($this->send());
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer new'));
    }

    public function test_an_expired_connection_is_reported_as_not_sent(): void
    {
        Http::fake([GmailApiTransport::TOKEN_URL => Http::response(['error' => 'invalid_grant'], 400)]);
        $this->assertFalse($this->send());
        Http::assertSentCount(1);
    }

    public function test_a_gmail_refusal_is_reported_as_not_sent(): void
    {
        Http::fake([
            GmailApiTransport::TOKEN_URL => self::token(),
            GmailApiTransport::SEND_URL => Http::response(['error' => ['message' => 'Limit exceeded']], 429),
        ]);
        $this->assertFalse($this->send());
    }

    public function test_missing_settings_send_nothing(): void
    {
        config(['services.gmail.refresh_token' => null]);
        Http::fake();

        $this->assertFalse($this->send());
        Http::assertNothingSent();
    }
}

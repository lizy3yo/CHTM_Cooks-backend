<?php

namespace Tests\Feature;

use App\Services\EmailService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** MAIL_MAILER=brevo sends through Brevo's HTTPS API. Nothing leaves the test. */
class BrevoMailTest extends TestCase
{
    private const ENDPOINT = 'https://api.brevo.com/v3/smtp/email';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'mail.default' => 'brevo',
            'mail.from' => ['address' => 'lab@example.com', 'name' => 'CHTM Cooks'],
            'services.brevo.key' => 'test-key',
        ]);
    }

    public function test_an_email_is_posted_to_brevo(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['messageId' => '<abc@brevo>'], 201)]);

        $this->assertTrue(EmailService::sendSignInCodeEmail('student@example.com', 'Ana', '123456', 10));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::ENDPOINT
            && $request->hasHeader('api-key', 'test-key')
            && $request['sender'] === ['email' => 'lab@example.com', 'name' => 'CHTM Cooks']
            && $request['to'] === [['email' => 'student@example.com']]
            && $request['subject'] === '123456 is your CHTM Cooks sign-in code'
            && str_contains($request['htmlContent'], '123456'));
    }

    public function test_a_refusal_is_reported_as_not_sent(): void
    {
        Http::fake([self::ENDPOINT => Http::response(['message' => 'Key not found'], 401)]);

        $this->assertFalse(EmailService::sendSignInCodeEmail('student@example.com', 'Ana', '123456', 10));
    }

    public function test_an_unreachable_brevo_is_reported_as_not_sent(): void
    {
        Http::fake([self::ENDPOINT => Http::failedConnection()]);

        $this->assertFalse(EmailService::sendSignInCodeEmail('student@example.com', 'Ana', '123456', 10));
    }

    public function test_a_missing_key_sends_nothing(): void
    {
        config(['services.brevo.key' => null]);
        Http::fake();

        $this->assertFalse(EmailService::sendSignInCodeEmail('student@example.com', 'Ana', '123456', 10));
        Http::assertNothingSent();
    }
}

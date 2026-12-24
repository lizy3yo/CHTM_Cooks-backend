<?php

namespace App\Mail;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail from a Gmail account through the Gmail API (MAIL_MAILER=gmail),
 * for hosts that block SMTP ports, such as Render's free plan. The refresh
 * token comes from `php artisan gmail:connect`. Gmail always sends as the
 * connected account, so MAIL_FROM_ADDRESS should be that account.
 */
class GmailApiTransport extends AbstractTransport
{
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const SEND_URL = 'https://gmail.googleapis.com/upload/gmail/v1/users/me/messages/send?uploadType=media';
    private const TIMEOUT_SECONDS = 15;

    public function __construct(
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly string $refreshToken,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->clientId === '' || $this->clientSecret === '' || $this->refreshToken === '') {
            throw new TransportException('GMAIL_CLIENT_ID, GMAIL_CLIENT_SECRET and GMAIL_REFRESH_TOKEN must all be set.');
        }
        // Gmail reads the recipients from the headers, and Bcc is never
        // written there, so those people would silently get nothing.
        if (MessageConverter::toEmail($message->getOriginalMessage())->getBcc()) {
            throw new TransportException('The Gmail API transport does not send Bcc.');
        }

        try {
            $response = $this->post($message->toString());
            if ($response->status() === 401) {
                // The saved access token was revoked early: get a new one, once.
                Cache::forget($this->cacheKey());
                $response = $this->post($message->toString());
            }
        } catch (ConnectionException $e) {
            throw new TransportException('Could not reach Google: ' . $e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new TransportException(sprintf(
                'Gmail refused the email (HTTP %d): %s',
                $response->status(),
                $response->json('error.message') ?? 'no reason given',
            ));
        }
    }

    private function post(string $mime): Response
    {
        return Http::withToken($this->accessToken())
            ->timeout(self::TIMEOUT_SECONDS)
            ->withBody($mime, 'message/rfc822')
            ->post(self::SEND_URL);
    }

    /** Google's access tokens last an hour; one is shared, encrypted, until just before that. */
    private function accessToken(): string
    {
        if ($saved = Cache::get($this->cacheKey())) {
            return Crypt::decryptString($saved);
        }

        $response = Http::asForm()->timeout(self::TIMEOUT_SECONDS)->post(self::TOKEN_URL, [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $this->refreshToken,
            'grant_type' => 'refresh_token',
        ]);
        $token = $response->json('access_token');
        if ($response->failed() || !$token) {
            $error = $response->json('error') ?? 'HTTP ' . $response->status();
            throw new TransportException("Google did not accept the Gmail connection ({$error})."
                . ($error === 'invalid_grant' ? ' It has expired or was revoked: run `php artisan gmail:connect` and update GMAIL_REFRESH_TOKEN.' : ''));
        }

        $seconds = max(60, (int) $response->json('expires_in', 3600) - 300);
        Cache::put($this->cacheKey(), Crypt::encryptString($token), $seconds);
        return $token;
    }

    private function cacheKey(): string
    {
        return 'gmail-api-token:' . hash('sha256', $this->clientId . '|' . $this->refreshToken);
    }

    public function __toString(): string
    {
        return 'gmail';
    }
}

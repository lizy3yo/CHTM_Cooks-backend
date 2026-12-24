<?php

namespace App\Console\Commands;

use App\Mail\GmailApiTransport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * Run once on your own PC: signs in to the Gmail account that sends the app's
 * emails and prints the GMAIL_REFRESH_TOKEN to set on the host. It asks
 * Google only for permission to send, never to read mail.
 */
class GmailConnect extends Command
{
    protected $signature = 'gmail:connect {--port=8765 : Local port Google returns to}';
    protected $description = 'Connect the Gmail account that sends the app\'s emails';

    private const SCOPE = 'https://www.googleapis.com/auth/gmail.send';
    private const WAIT_SECONDS = 600;

    public function handle(): int
    {
        $clientId = (string) config('services.gmail.client_id');
        $clientSecret = (string) config('services.gmail.client_secret');
        if ($clientId === '' || $clientSecret === '') {
            $this->error('Add GMAIL_CLIENT_ID and GMAIL_CLIENT_SECRET to backend/.env first.');
            return self::FAILURE;
        }

        $port = (int) $this->option('port');
        $server = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $reason);
        if (!$server) {
            $this->error("Port {$port} is in use ({$reason}). Try --port=8766.");
            return self::FAILURE;
        }

        $redirect = "http://127.0.0.1:{$port}";
        $state = Str::random(40);
        $verifier = Str::random(64);
        $link = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => self::SCOPE,
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]);
        $this->line('Sign in with the Gmail account that sends the emails, in the browser page that opens.');
        $this->line('If none opens, copy this whole link into your browser (it works for this run only):');
        $this->newLine();
        $this->line($link);
        $this->newLine();
        self::openBrowser($link);
        $this->line('Waiting up to ' . intdiv(self::WAIT_SECONDS, 60) . ' minutes. Keep this window open...');

        $answer = $this->waitForGoogle($server, $state);
        fclose($server);
        if (!isset($answer['code'])) {
            $this->error(isset($answer['error']) ? "Google returned: {$answer['error']}" : 'No sign-in was received in time. Run the command again.');
            return self::FAILURE;
        }

        $response = Http::asForm()->timeout(20)->post(GmailApiTransport::TOKEN_URL, [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'code' => $answer['code'],
            'code_verifier' => $verifier,
            'redirect_uri' => $redirect,
            'grant_type' => 'authorization_code',
        ]);
        $refreshToken = $response->json('refresh_token');
        if ($response->failed() || !$refreshToken) {
            $this->error('Google did not give a key: ' . ($response->json('error_description') ?? $response->json('error') ?? 'HTTP ' . $response->status()));
            return self::FAILURE;
        }
        // The consent screen lets the permission be left unticked.
        if (!in_array(self::SCOPE, explode(' ', (string) $response->json('scope')), true)) {
            $this->error('Permission to send email was not given. Run this again and tick that box on Google\'s page.');
            return self::FAILURE;
        }

        $this->info('Connected. Set this on your host, and keep it private:');
        $this->newLine();
        $this->line("GMAIL_REFRESH_TOKEN={$refreshToken}");
        return self::SUCCESS;
    }

    /** Best effort: the link is printed too. No shell, so the link's & signs are safe. */
    public static function openBrowser(string $link): void
    {
        $command = match (PHP_OS_FAMILY) {
            'Windows' => ['rundll32', 'url.dll,FileProtocolHandler', $link],
            'Darwin' => ['open', $link],
            default => null,
        };
        if ($command) {
            rescue(fn () => Process::timeout(10)->run($command), report: false);
        }
    }

    /**
     * Answers the browser until Google's redirect arrives. Requests without
     * our state (favicon, idle browser connections) are ignored.
     *
     * @param resource $server
     * @return array<string, string>
     */
    private function waitForGoogle($server, string $state): array
    {
        $deadline = time() + self::WAIT_SECONDS;
        while (($left = $deadline - time()) > 0) {
            $browser = @stream_socket_accept($server, $left);
            if (!$browser) {
                continue;
            }
            stream_set_timeout($browser, 2);
            $target = explode(' ', (string) fgets($browser))[1] ?? '';
            while (($line = fgets($browser)) !== false && trim($line) !== '');
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

            $ours = is_string($query['state'] ?? null) && hash_equals($state, $query['state']);
            $body = $ours ? 'Done. You can close this tab and go back to the terminal.' : 'Not found.';
            @fwrite($browser, 'HTTP/1.1 ' . ($ours ? '200 OK' : '404 Not Found') . "\r\nContent-Type: text/plain\r\nContent-Length: "
                . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
            fclose($browser);
            if ($ours) {
                return array_filter($query, 'is_string');
            }
        }
        return [];
    }
}

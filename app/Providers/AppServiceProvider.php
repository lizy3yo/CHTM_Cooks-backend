<?php

namespace App\Providers;

use App\Helpers\ClientIp;
use App\Http\Middleware\JwtAuthenticate;
use App\Mail\BrevoTransport;
use App\Mail\GmailApiTransport;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->defineRateLimiters();
        $this->neverEmailBaseStaffAccounts();
        Mail::extend('brevo', fn () => new BrevoTransport((string) config('services.brevo.key')));
        Mail::extend('gmail', fn () => new GmailApiTransport(
            (string) config('services.gmail.client_id'),
            (string) config('services.gmail.client_secret'),
            (string) config('services.gmail.refresh_token'),
        ));
    }

    /** Cancels any email to a base staff address, whichever code sends it. */
    private function neverEmailBaseStaffAccounts(): void
    {
        Event::listen(MessageSending::class, function (MessageSending $event) {
            $message = $event->message;
            foreach ([...$message->getTo(), ...$message->getCc(), ...$message->getBcc()] as $address) {
                if (User::isBaseStaffEmail($address->getAddress())) {
                    Log::info("Email not sent: {$address->getAddress()} is a base staff account, which is never emailed.");
                    return false;
                }
            }
            return null;
        });
    }

    /**
     * Named limiters for the public auth routes and the AI chat (routes/api.php).
     *
     * Keyed by the browser's address (ClientIp, not $request->ip(), which is
     * the BFF's) and, where it matters, by account email or user id. Every
     * limit in a limiter needs its own key prefix, or they share a counter.
     */
    private function defineRateLimiters(): void
    {
        // Sign-in by password. A whole class signs in from the campus network
        // behind one public address, so the per-address caps leave room for a
        // section signing in at once; one account gets far fewer tries (and
        // SecurityAudit locks it after repeated failures).
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));
            return [
                self::limit(Limit::perMinute(10), 'acct|' . $email . '|' . ClientIp::of($request)),
                self::limit(Limit::perMinute(90), 'min|' . ClientIp::of($request)),
                self::limit(Limit::perHour(600), 'hour|' . ClientIp::of($request)),
            ];
        });

        // Emailed code (verify and resend share the counter). Per challenge
        // attempts are capped in TwoFactor itself.
        RateLimiter::for('two-factor', fn (Request $request) => [
            self::limit(Limit::perMinute(60), 'min|' . ClientIp::of($request)),
            self::limit(Limit::perHour(400), 'hour|' . ClientIp::of($request)),
        ]);

        // Forgot-password and resend-verification: both send email.
        RateLimiter::for('auth-email', function (Request $request) {
            $route = $request->path();
            $email = strtolower(trim((string) $request->input('email', '')));
            return [
                self::limit(Limit::perMinutes(10, 3), 'email|' . $route . '|' . ($email !== '' ? $email : ClientIp::of($request))),
                self::limit(Limit::perHour(30), 'ip|' . $route . '|' . ClientIp::of($request)),
            ];
        });

        // Submitting a new password with an emailed reset token.
        RateLimiter::for('password-reset', fn (Request $request) => [
            self::limit(Limit::perMinute(20), 'min|' . ClientIp::of($request)),
            self::limit(Limit::perHour(100), 'hour|' . ClientIp::of($request)),
        ]);

        // AI chat: per account when signed in, tighter per address for guests.
        RateLimiter::for('ai-chat', function (Request $request) {
            if ($user = JwtAuthenticate::optionalUser($request)) {
                return [
                    self::limit(Limit::perMinute(10), 'user-min|' . $user->id),
                    self::limit(Limit::perDay(100), 'user-day|' . $user->id),
                ];
            }
            return [
                self::limit(Limit::perMinute(10), 'guest-min|' . ClientIp::of($request)),
                self::limit(Limit::perDay(200), 'guest-day|' . ClientIp::of($request)),
            ];
        });
    }

    /** A keyed limit answering with the API's usual JSON error when exceeded. */
    private static function limit(Limit $limit, string $key): Limit
    {
        return $limit->by($key)->response(fn (Request $request, array $headers) => response()->json([
            'error' => 'Too many requests. Please wait a moment and try again.',
            'code' => 'RATE_LIMITED',
            'retryAfter' => (int) ($headers['Retry-After'] ?? 60),
        ], 429, $headers));
    }
}

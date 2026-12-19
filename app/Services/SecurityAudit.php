<?php

namespace App\Services;

use App\Helpers\ClientIp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Writes the security trail: sign-ins, sign-outs, rejected sign-ins and
 * staff/student writes. A failure to record never blocks the action itself.
 */
class SecurityAudit
{
    /** Rejected sign-ins allowed per account and address within LOCKOUT_MINUTES. */
    public const MAX_FAILED_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES = 15;
    /** Rejected sign-ins allowed per account from all addresses within ACCOUNT_LOCKOUT_MINUTES. */
    public const MAX_ACCOUNT_FAILED_ATTEMPTS = 20;
    public const ACCOUNT_LOCKOUT_MINUTES = 60;

    /** How long each trail is kept (see the daily prune in routes/console.php). */
    public const KEEP_REQUEST_EVENTS_DAYS = 90;
    public const KEEP_FAILED_LOGINS_DAYS = 90;
    public const KEEP_AUTH_EVENTS_DAYS = 365;

    public static function recordAuth(string $action, User $user, Request $request): void
    {
        try {
            DB::table('auth_audit_events')->insert([
                'user_id' => $user->id,
                'action' => $action,
                'user_name' => trim("{$user->first_name} {$user->last_name}"),
                'user_role' => $user->role,
                'email' => $user->email,
                'ip_address' => ClientIp::of($request),
                'user_agent' => self::agent($request),
                'occurred_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('auth audit write failed: ' . $e->getMessage());
        }
    }

    public static function recordFailedLogin(?string $email, string $reason, Request $request): void
    {
        try {
            // Table from the 2026_06_05 audit migration (ip, email, reason, risk, occurred_at).
            DB::table('failed_login_attempts')->insert([
                'ip' => ClientIp::of($request) ?? 'unknown',
                'email' => $email ? mb_substr($email, 0, 255) : '',
                'reason' => $reason,
                'risk' => self::risk($reason),
                'user_agent' => self::agent($request),
                'occurred_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('failed-login write failed: ' . $e->getMessage());
        }
    }

    /**
     * True when sign-in to the account is refused for now:
     * - MAX_FAILED_ATTEMPTS rejected sign-ins for the account from this
     *   address in the last LOCKOUT_MINUTES (so one attacker cannot lock an
     *   account for everyone else, and a shared campus network is not locked
     *   out by one person), or
     * - MAX_ACCOUNT_FAILED_ATTEMPTS for the account from any address in the
     *   last ACCOUNT_LOCKOUT_MINUTES (stops guessing spread over many addresses).
     */
    public static function isLockedOut(string $email, ?string $ip): bool
    {
        $failures = fn () => DB::table('failed_login_attempts')
            ->where('email', $email)
            ->where('reason', '!=', 'too_many_attempts');

        $fromHere = $failures()
            ->where('ip', $ip ?? 'unknown')
            ->where('occurred_at', '>=', Carbon::now()->subMinutes(self::LOCKOUT_MINUTES))
            ->count();
        if ($fromHere >= self::MAX_FAILED_ATTEMPTS) return true;

        return $failures()
            ->where('occurred_at', '>=', Carbon::now()->subMinutes(self::ACCOUNT_LOCKOUT_MINUTES))
            ->count() >= self::MAX_ACCOUNT_FAILED_ATTEMPTS;
    }

    public static function isBlockedIp(?string $ip): bool
    {
        if (!$ip) return false;
        foreach (SystemSettings::get(SystemSettings::SECURITY)['value']['blockedIPs'] ?? [] as $rule) {
            if (is_string($rule) && ClientIp::matches($ip, $rule)) return true;
        }
        return false;
    }

    public static function recordRequest(Request $request, int $status, int $elapsedMs): void
    {
        $user = $request->user();
        if (!$user) return;

        try {
            DB::table('request_audit_events')->insert([
                'request_id' => (string) \Illuminate\Support\Str::uuid(),
                'user_id' => $user->id,
                'user_name' => trim("{$user->first_name} {$user->last_name}"),
                'user_role' => $user->role,
                'method' => strtoupper($request->method()),
                'path' => mb_substr('/' . ltrim($request->path(), '/'), 0, 255),
                'status_code' => $status,
                'response_time_ms' => max(0, $elapsedMs),
                'ip_address' => ClientIp::of($request),
                'user_agent' => self::agent($request),
                'occurred_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('request audit write failed: ' . $e->getMessage());
        }
    }

    /** Daily housekeeping: drop trail rows past their keep period. */
    public static function prune(): void
    {
        $now = Carbon::now();
        DB::table('request_audit_events')->where('occurred_at', '<', $now->copy()->subDays(self::KEEP_REQUEST_EVENTS_DAYS))->delete();
        DB::table('failed_login_attempts')->where('occurred_at', '<', $now->copy()->subDays(self::KEEP_FAILED_LOGINS_DAYS))->delete();
        DB::table('auth_audit_events')->where('occurred_at', '<', $now->copy()->subDays(self::KEEP_AUTH_EVENTS_DAYS))->delete();
        UserSessions::prune();
        TwoFactor::prune();
    }

    private static function risk(string $reason): string
    {
        return match ($reason) {
            'too_many_attempts', 'account_disabled' => 'high',
            'invalid_password' => 'medium',
            default => 'low',
        };
    }

    private static function agent(Request $request): ?string
    {
        $agent = $request->userAgent();
        return $agent ? mb_substr($agent, 0, 512) : null;
    }
}

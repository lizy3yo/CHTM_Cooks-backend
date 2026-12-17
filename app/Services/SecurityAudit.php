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
    /** Rejected sign-ins allowed per account within LOCKOUT_MINUTES. */
    public const MAX_FAILED_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES = 15;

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
     * True when the account has had MAX_FAILED_ATTEMPTS rejected sign-ins in
     * the last LOCKOUT_MINUTES. Counted per account (not per address) so a
     * shared campus network does not lock out everyone behind it.
     */
    public static function isLockedOut(string $email): bool
    {
        return DB::table('failed_login_attempts')
            ->where('email', $email)
            ->where('reason', '!=', 'too_many_attempts')
            ->where('occurred_at', '>=', Carbon::now()->subMinutes(self::LOCKOUT_MINUTES))
            ->count() >= self::MAX_FAILED_ATTEMPTS;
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

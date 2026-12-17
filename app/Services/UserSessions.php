<?php

namespace App\Services;

use App\Helpers\ClientIp;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server-side sessions behind the JWTs: Force Logout and the idle timeout.
 *
 * Activity: only requests the browser marks with `X-User-Active: 1` (sent
 * while the person is actually using the page) and full page loads count.
 * Background polling and live updates do not, so an unattended screen still
 * times out.
 */
class UserSessions
{
    /** Activity is written at most this often per session. */
    private const ACTIVITY_WRITE_SECONDS = 60;

    public const REVOKED = 'SESSION_REVOKED';
    public const IDLE = 'SESSION_IDLE_TIMEOUT';
    public const ENDED = 'SESSION_ENDED';

    /** What the person is told when their session can no longer be used. */
    public static function message(string $code): string
    {
        return match ($code) {
            self::IDLE => 'You were signed out after ' . self::idleTimeoutMinutes() . ' minutes without activity. Please sign in again.',
            self::REVOKED => 'Your session was ended by an administrator. Please sign in again.',
            default => 'You have been signed out. Please sign in again.',
        };
    }

    public static function start(User $user, Request $request, bool $remember): string
    {
        $id = Str::random(40);
        $now = Carbon::now();
        DB::table('user_sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'remember' => $remember,
            'ip_address' => ClientIp::of($request),
            'user_agent' => ($ua = $request->userAgent()) ? mb_substr($ua, 0, 512) : null,
            'created_at' => $now,
            'last_activity_at' => $now,
        ]);
        return $id;
    }

    public static function idleTimeoutMinutes(): int
    {
        return (int) (SystemSettings::get(SystemSettings::SECURITY)['value']['sessionTimeoutMinutes'] ?? 30);
    }

    /**
     * Null when the token may be used; otherwise the error code to return.
     *
     * @param array<string, mixed> $payload verified JWT payload
     */
    public static function check(array $payload, User $user, Request $request, bool $countActivity): ?string
    {
        // Force Logout ends every token issued up to that moment.
        if ($user->sessions_revoked_at && (int) ($payload['iat'] ?? 0) <= Carbon::parse($user->sessions_revoked_at)->getTimestamp()) {
            return self::REVOKED;
        }

        $sid = $payload['sid'] ?? null;
        if (!$sid) return null; // token from before sessions were recorded

        $session = DB::table('user_sessions')->where('id', $sid)->first();
        if (!$session || (int) $session->user_id !== (int) $user->id) {
            return self::ENDED;
        }
        if ($session->revoked_at) {
            return match ($session->revoked_reason) {
                'idle_timeout' => self::IDLE,
                'forced_by_admin' => self::REVOKED,
                default => self::ENDED, // signed out (e.g. in another tab)
            };
        }

        $now = Carbon::now();
        $lastActivity = Carbon::parse($session->last_activity_at);
        if (!$session->remember && $lastActivity->lt($now->copy()->subMinutes(self::idleTimeoutMinutes()))) {
            self::revoke($sid, 'idle_timeout');
            return self::IDLE;
        }

        $active = $countActivity && ($request->header('X-User-Active') === '1');
        if ($active && $lastActivity->lt($now->copy()->subSeconds(self::ACTIVITY_WRITE_SECONDS))) {
            DB::table('user_sessions')->where('id', $sid)->update(['last_activity_at' => $now]);
        }
        return null;
    }

    /** True for a "Keep me signed in" session (exempt from the idle timeout). */
    public static function isRemembered(?string $sid): bool
    {
        if (!$sid) return false;
        return (bool) DB::table('user_sessions')->where('id', $sid)->value('remember');
    }

    public static function revoke(string $sid, string $reason): void
    {
        DB::table('user_sessions')->where('id', $sid)->whereNull('revoked_at')
            ->update(['revoked_at' => Carbon::now(), 'revoked_reason' => $reason]);
    }

    /** Force Logout: ends every session and "Keep me signed in" token of the user. */
    public static function revokeAll(User $user, string $reason): void
    {
        $now = Carbon::now();
        DB::table('user_sessions')->where('user_id', $user->id)->whereNull('revoked_at')
            ->update(['revoked_at' => $now, 'revoked_reason' => $reason]);
        DB::table('remember_tokens')->where('user_id', $user->id)->delete();
        $user->sessions_revoked_at = $now;
        $user->save();
    }

    /**
     * Live sessions (not ended, not past the idle timeout), newest activity
     * first, one per user.
     *
     * @return \Illuminate\Support\Collection<int, object>
     */
    public static function active()
    {
        $cutoff = Carbon::now()->subMinutes(self::idleTimeoutMinutes());
        return DB::table('user_sessions')
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->where('remember', true)->orWhere('last_activity_at', '>=', $cutoff))
            // "Keep me signed in" sessions can live 30 days; list the recent ones.
            ->where('last_activity_at', '>=', Carbon::now()->subDays(1))
            ->orderByDesc('last_activity_at')
            ->get()
            ->unique('user_id')
            ->values();
    }

    /** Daily housekeeping: drop sessions ended or unused for 30 days. */
    public static function prune(): void
    {
        DB::table('user_sessions')->where('last_activity_at', '<', Carbon::now()->subDays(30))->delete();
    }
}

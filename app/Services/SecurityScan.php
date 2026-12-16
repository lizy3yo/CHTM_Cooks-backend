<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * "Run Security Audit" on the superadmin Security page: a set of checks over
 * accounts, sign-in activity, sessions and server configuration. Each check
 * passes or reports a finding with what to do about it. The latest report is
 * kept, so the page's risk level shows it on every visit.
 */
class SecurityScan
{
    private const STORE_KEY = 'security_audit_last';
    private const STAFF_ROLES = ['superadmin', 'admin', 'custodian', 'instructor'];
    private const MAX_ITEMS = 20;

    /** @return array<string, mixed> */
    public static function run(?int $byUserId, ?string $byName): array
    {
        $checks = [
            self::serverConfig(),
            self::secrets(),
            self::staffStartingPasswords(),
            self::dormantStaff(),
            self::lockedAccounts(),
            self::repeatedFailures(),
            self::noisyAddresses(),
            self::superadminCount(),
            self::sessionTimeout(),
            self::rememberedPrivilegedSessions(),
            self::auditTrail(),
        ];

        $failed = array_filter($checks, fn ($c) => $c['status'] !== 'pass');
        $severities = array_column($failed, 'severity');
        $risk = in_array('high', $severities, true) ? 'high'
            : (in_array('medium', $severities, true) ? 'medium' : 'low');

        $report = [
            'ranAt' => Carbon::now()->toIso8601String(),
            'ranBy' => $byName,
            'riskLevel' => $risk,
            'summary' => [
                'passed' => count($checks) - count($failed),
                'high' => count(array_keys($severities, 'high', true)),
                'medium' => count(array_keys($severities, 'medium', true)),
                'low' => count(array_keys($severities, 'low', true)),
            ],
            'checks' => $checks,
        ];

        $now = Carbon::now();
        $row = ['value' => json_encode($report), 'updated_by' => $byUserId, 'updated_at' => $now];
        if (DB::table('system_settings')->where('key', self::STORE_KEY)->exists()) {
            DB::table('system_settings')->where('key', self::STORE_KEY)->update($row);
        } else {
            DB::table('system_settings')->insert($row + ['key' => self::STORE_KEY, 'created_at' => $now]);
        }

        return $report;
    }

    /** The latest report, or null if the audit has never run. */
    public static function last(): ?array
    {
        $value = DB::table('system_settings')->where('key', self::STORE_KEY)->value('value');
        return $value ? json_decode($value, true) : null;
    }

    // ─── Checks ────────────────────────────────────────────────────────────

    private static function serverConfig(): array
    {
        $debug = (bool) config('app.debug');
        $production = app()->environment('production');
        if ($debug && $production) {
            return self::finding('server-debug', 'high', 'Server debug mode',
                'Debug mode is on on the live server: error pages can show code, settings and data. Set APP_DEBUG=false.');
        }
        if ($debug) {
            return self::finding('server-debug', 'low', 'Server debug mode',
                'Debug mode is on (APP_ENV=' . app()->environment() . '). Fine on a development machine; make sure APP_DEBUG=false on the live server.');
        }
        return self::pass('server-debug', 'Server debug mode', 'Debug mode is off.');
    }

    private static function secrets(): array
    {
        $problems = [];
        $jwt = (string) env('JWT_SECRET', '');
        $refresh = (string) env('REFRESH_SECRET', '');
        if (strlen($jwt) < 32) $problems[] = 'JWT_SECRET is shorter than 32 characters';
        if (strlen($refresh) < 32) $problems[] = 'REFRESH_SECRET is shorter than 32 characters';
        if ($jwt !== '' && $jwt === $refresh) $problems[] = 'JWT_SECRET and REFRESH_SECRET are the same';
        $key = base64_decode((string) env('API_ENCRYPTION_KEY', ''), true);
        if ($key === false || strlen($key) !== 32) $problems[] = 'API_ENCRYPTION_KEY is missing or not 32 bytes';

        return $problems
            ? self::finding('server-secrets', 'high', 'Sign-in and encryption keys',
                'Weak or missing keys make sign-in tokens or traffic easier to forge. Set long random values on the server.', $problems)
            : self::pass('server-secrets', 'Sign-in and encryption keys', 'All keys are set, long enough and distinct.');
    }

    private static function staffStartingPasswords(): array
    {
        $rows = DB::table('users')
            ->whereIn('role', self::STAFF_ROLES)
            ->where('is_active', true)
            ->where('must_change_password', true)
            ->orderBy('role')
            ->get(['email', 'role']);

        return $rows->isNotEmpty()
            ? self::finding('staff-starting-password', 'high', 'Staff accounts on a starting password',
                "{$rows->count()} staff account(s) still use the password they were created with. Ask them to sign in and choose their own, or deactivate unused ones.",
                $rows->map(fn ($r) => "{$r->email} ({$r->role})")->all())
            : self::pass('staff-starting-password', 'Staff accounts on a starting password', 'Every active staff account has chosen its own password.');
    }

    private static function dormantStaff(): array
    {
        $cutoff = Carbon::now()->subDays(90);
        $rows = DB::table('users')
            ->whereIn('role', self::STAFF_ROLES)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('last_login')->orWhere('last_login', '<', $cutoff))
            ->orderBy('last_login')
            ->get(['email', 'role', 'last_login']);

        return $rows->isNotEmpty()
            ? self::finding('dormant-staff', 'medium', 'Unused staff accounts',
                "{$rows->count()} active staff account(s) have not signed in for 90 days or more. Deactivate the ones no longer needed.",
                $rows->map(fn ($r) => "{$r->email} ({$r->role}) — " . ($r->last_login ? 'last sign-in ' . Carbon::parse($r->last_login)->toDateString() : 'never signed in'))->all())
            : self::pass('dormant-staff', 'Unused staff accounts', 'Every active staff account was used in the last 90 days.');
    }

    private static function lockedAccounts(): array
    {
        $rows = DB::table('failed_login_attempts')
            ->where('reason', '!=', 'too_many_attempts')
            ->where('occurred_at', '>=', Carbon::now()->subMinutes(SecurityAudit::LOCKOUT_MINUTES))
            ->where('email', '!=', '')
            ->groupBy('email')
            ->havingRaw('COUNT(*) >= ?', [SecurityAudit::MAX_FAILED_ATTEMPTS])
            ->pluck('email');

        return $rows->isNotEmpty()
            ? self::finding('locked-accounts', 'medium', 'Accounts locked right now',
                "{$rows->count()} account(s) are locked after " . SecurityAudit::MAX_FAILED_ATTEMPTS . ' wrong passwords. If the owner did not do this, someone may be guessing their password.',
                $rows->all())
            : self::pass('locked-accounts', 'Accounts locked right now', 'No account is locked.');
    }

    private static function repeatedFailures(): array
    {
        $rows = DB::table('failed_login_attempts')
            ->where('occurred_at', '>=', Carbon::now()->subDay())
            ->where('email', '!=', '')
            ->groupBy('email')
            ->havingRaw('COUNT(*) >= 3')
            ->selectRaw('email, COUNT(*) as attempts')
            ->orderByDesc('attempts')
            ->get();

        return $rows->isNotEmpty()
            ? self::finding('repeated-failures', 'low', 'Repeated failed sign-ins (24 hours)',
                "{$rows->count()} account(s) had 3 or more failed sign-ins in the last day.",
                $rows->map(fn ($r) => "{$r->email} — {$r->attempts} attempts")->all())
            : self::pass('repeated-failures', 'Repeated failed sign-ins (24 hours)', 'No account had 3 or more failed sign-ins in the last day.');
    }

    private static function noisyAddresses(): array
    {
        $rows = DB::table('failed_login_attempts')
            ->where('occurred_at', '>=', Carbon::now()->subDay())
            ->groupBy('ip')
            ->havingRaw('COUNT(*) >= 10')
            ->selectRaw('ip, COUNT(*) as attempts, COUNT(DISTINCT email) as accounts')
            ->orderByDesc('attempts')
            ->get()
            ->reject(fn ($r) => SecurityAudit::isBlockedIp($r->ip))
            ->values();

        return $rows->isNotEmpty()
            ? self::finding('noisy-addresses', 'medium', 'Addresses with many failed sign-ins',
                "{$rows->count()} address(es) failed to sign in 10 or more times in the last day and are not blocked. Consider adding them under Access Control.",
                $rows->map(fn ($r) => "{$r->ip} — {$r->attempts} attempts on {$r->accounts} account(s)")->all())
            : self::pass('noisy-addresses', 'Addresses with many failed sign-ins', 'No unblocked address failed 10 or more times in the last day.');
    }

    private static function superadminCount(): array
    {
        $count = DB::table('users')->where('role', 'superadmin')->where('is_active', true)->count();
        return $count > 3
            ? self::finding('superadmin-count', 'low', 'Number of superadmins',
                "There are {$count} active superadmin accounts. Keep full access to as few people as possible (3 or fewer).")
            : self::pass('superadmin-count', 'Number of superadmins', "{$count} active superadmin account(s).");
    }

    private static function sessionTimeout(): array
    {
        $minutes = UserSessions::idleTimeoutMinutes();
        return $minutes > 120
            ? self::finding('session-timeout', 'low', 'Session timeout',
                "Idle sessions stay signed in for {$minutes} minutes. On shared lab computers, 60 minutes or less is safer.")
            : self::pass('session-timeout', 'Session timeout', "Idle sessions are signed out after {$minutes} minutes.");
    }

    private static function rememberedPrivilegedSessions(): array
    {
        $rows = DB::table('user_sessions as s')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->whereNull('s.revoked_at')
            ->where('s.remember', true)
            ->whereIn('u.role', ['superadmin', 'admin'])
            ->where('s.last_activity_at', '>=', Carbon::now()->subDays(30))
            ->distinct()
            ->pluck('u.email');

        return $rows->isNotEmpty()
            ? self::finding('remembered-admin-sessions', 'low', 'Admin sessions that never time out',
                "{$rows->count()} admin/superadmin account(s) used \"Keep me signed in\", which skips the idle timeout. Avoid it on shared computers; Force Logout ends these sessions.",
                $rows->all())
            : self::pass('remembered-admin-sessions', 'Admin sessions that never time out', 'No admin or superadmin uses "Keep me signed in".');
    }

    private static function auditTrail(): array
    {
        $recent = DB::table('auth_audit_events')->where('occurred_at', '>=', Carbon::now()->subDays(7))->exists();
        return $recent
            ? self::pass('audit-trail', 'Audit trail', 'Sign-ins and changes are being recorded.')
            : self::finding('audit-trail', 'low', 'Audit trail',
                'No sign-in was recorded in the last 7 days. If people have been using the system, check that the server is recording the audit trail.');
    }

    // ─── Helpers ───────────────────────────────────────────────────────────

    private static function pass(string $id, string $title, string $detail): array
    {
        return ['id' => $id, 'title' => $title, 'status' => 'pass', 'severity' => null, 'detail' => $detail, 'items' => [], 'more' => 0];
    }

    /** @param list<string> $items */
    private static function finding(string $id, string $severity, string $title, string $detail, array $items = []): array
    {
        return [
            'id' => $id,
            'title' => $title,
            'status' => 'fail',
            'severity' => $severity,
            'detail' => $detail,
            'items' => array_slice(array_values($items), 0, self::MAX_ITEMS),
            'more' => max(0, count($items) - self::MAX_ITEMS),
        ];
    }
}

<?php

namespace App\Services;

use App\Helpers\ClientIp;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Two-step sign-in by emailed code, on when the Security page's "Require
 * two-factor authentication" is set. Applies to every account except
 * EXEMPT_EMAILS.
 *
 * A code is 6 digits, valid CODE_MINUTES, MAX_ATTEMPTS tries per sign-in (a
 * resent code does not reset them); it can be sent again after
 * RESEND_SECONDS, up to MAX_SENDS times. Wrong codes are recorded as failed
 * sign-ins, so they count toward the sign-in lockout, which verify honours.
 *
 * In test mode (see deliveryAddress), codes go only to test inboxes, so
 * testing never emails real people.
 */
class TwoFactor
{
    public const CODE_MINUTES = 10;
    public const MAX_ATTEMPTS = 5;
    public const RESEND_SECONDS = 60;
    public const MAX_SENDS = 5;

    /**
     * The base staff accounts (DatabaseSeeder). Their addresses are not real
     * inboxes of ours, so a code could never be read; they sign in with the
     * password alone.
     */
    public const EXEMPT_EMAILS = [
        'superadmin@gmail.com',
        'admin@gmail.com',
        'custodian@gmail.com',
        'instructor@gmail.com',
    ];

    public static function required(User $user): bool
    {
        if (in_array(strtolower($user->email), self::EXEMPT_EMAILS, true)) {
            return false;
        }
        return (bool) (SystemSettings::get(SystemSettings::SECURITY)['value']['require2FA'] ?? false);
    }

    /** Password accepted: create the challenge and email the code. */
    public static function begin(User $user, Request $request, bool $remember): JsonResponse
    {
        $to = self::deliveryAddress($user);
        if (!$to) {
            self::logUnsent($user);
            return response()->json([
                'error' => 'Sign-in codes are not sent to this account on this test server.',
            ], 503);
        }

        $code = self::newCode();
        $id = Str::random(40);
        $now = Carbon::now();
        DB::table('two_factor_challenges')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'remember' => $remember,
            'attempts' => 0,
            'sends' => 1,
            'ip_address' => ClientIp::of($request),
            'expires_at' => $now->copy()->addMinutes(self::CODE_MINUTES),
            'last_sent_at' => $now,
            'created_at' => $now,
        ]);

        if (!EmailService::sendSignInCodeEmail($to, $user->first_name ?: 'there', $code, self::CODE_MINUTES)) {
            DB::table('two_factor_challenges')->where('id', $id)->delete();
            return response()->json(['error' => 'The sign-in code could not be sent. Please try again.'], 503);
        }

        return response()->json([
            'twoFactorRequired' => true,
            'challengeId' => $id,
            'sentTo' => self::mask($to),
            'expiresInSeconds' => self::CODE_MINUTES * 60,
            'resendInSeconds' => self::RESEND_SECONDS,
        ]);
    }

    /**
     * Checks a code. Returns [user, remember] on success, or a JSON error.
     *
     * @return array{0: User, 1: bool}|JsonResponse
     */
    public static function verify(string $challengeId, string $code, Request $request): array|JsonResponse
    {
        $row = DB::table('two_factor_challenges')->where('id', $challengeId)->first();
        $user = $row ? User::find($row->user_id) : null;

        if (!$row || !$user || !$user->is_active || $row->consumed_at
            || Carbon::parse($row->expires_at)->isPast() || $row->attempts >= self::MAX_ATTEMPTS) {
            return response()->json([
                'error' => 'This code has expired. Please sign in again.',
                'code' => 'TWO_FACTOR_EXPIRED',
            ], 401);
        }

        // The sign-in lockout covers codes too: once locked, this challenge
        // is spent and the sign-in has to start over later.
        if (SecurityAudit::isLockedOut($user->email, ClientIp::of($request))) {
            DB::table('two_factor_challenges')->where('id', $challengeId)->update(['attempts' => self::MAX_ATTEMPTS]);
            SecurityAudit::recordFailedLogin($user->email, 'too_many_attempts', $request);
            return response()->json([
                'error' => 'Too many failed sign-in attempts. Please try again later.',
                'code' => 'TWO_FACTOR_EXPIRED',
            ], 429);
        }

        if (!preg_match('/^\d{6}$/', $code) || !Hash::check($code, $row->code_hash)) {
            $attempts = $row->attempts + 1;
            DB::table('two_factor_challenges')->where('id', $challengeId)->update(['attempts' => $attempts]);
            SecurityAudit::recordFailedLogin($user->email, 'invalid_2fa_code', $request);
            $left = self::MAX_ATTEMPTS - $attempts;
            return $left > 0
                ? response()->json(['error' => "Incorrect code. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.'], 401)
                : response()->json([
                    'error' => 'Too many incorrect codes. Please sign in again.',
                    'code' => 'TWO_FACTOR_EXPIRED',
                ], 401);
        }

        DB::table('two_factor_challenges')->where('id', $challengeId)->update(['consumed_at' => Carbon::now()]);
        return [$user, (bool) $row->remember];
    }

    public static function resend(string $challengeId): JsonResponse
    {
        $row = DB::table('two_factor_challenges')->where('id', $challengeId)->first();
        $user = $row ? User::find($row->user_id) : null;
        if (!$row || !$user || $row->consumed_at || $row->attempts >= self::MAX_ATTEMPTS
            || Carbon::parse($row->created_at)->lt(Carbon::now()->subHour())) {
            return response()->json([
                'error' => 'This sign-in has expired. Please sign in again.',
                'code' => 'TWO_FACTOR_EXPIRED',
            ], 401);
        }

        $wait = self::RESEND_SECONDS - Carbon::parse($row->last_sent_at)->diffInSeconds(Carbon::now(), true);
        if ($wait > 0) {
            return response()->json(['error' => 'Please wait ' . (int) ceil($wait) . ' seconds before asking for a new code.'], 429);
        }
        if ($row->sends >= self::MAX_SENDS) {
            return response()->json(['error' => 'Too many codes sent. Please sign in again later.'], 429);
        }

        $to = self::deliveryAddress($user);
        $code = self::newCode();
        if (!$to || !EmailService::sendSignInCodeEmail($to, $user->first_name ?: 'there', $code, self::CODE_MINUTES)) {
            return response()->json(['error' => 'The sign-in code could not be sent. Please try again.'], 503);
        }

        $now = Carbon::now();
        DB::table('two_factor_challenges')->where('id', $challengeId)->update([
            'code_hash' => Hash::make($code),
            // attempts is kept: a new code does not grant new guesses.
            'sends' => $row->sends + 1,
            'expires_at' => $now->copy()->addMinutes(self::CODE_MINUTES),
            'last_sent_at' => $now,
        ]);

        return response()->json([
            'success' => true,
            'sentTo' => self::mask($to),
            'expiresInSeconds' => self::CODE_MINUTES * 60,
            'resendInSeconds' => self::RESEND_SECONDS,
        ]);
    }

    /**
     * Where the code goes: the account's own email.
     *
     * Test mode, on only when MAIL_TEST_STAFF_INBOX or
     * MAIL_TEST_ALLOWED_RECIPIENTS is set (never in production): staff codes go
     * to MAIL_TEST_STAFF_INBOX and student codes only to addresses listed in
     * MAIL_TEST_ALLOWED_RECIPIENTS; any other account gets no email, so testing
     * never reaches real people.
     */
    public static function deliveryAddress(User $user): ?string
    {
        $testMode = trim((string) env('MAIL_TEST_STAFF_INBOX', '')) !== ''
            || trim((string) env('MAIL_TEST_ALLOWED_RECIPIENTS', '')) !== '';
        if (app()->environment('production') || !$testMode) {
            return $user->email;
        }

        if ($user->role !== 'student') {
            $inbox = trim((string) env('MAIL_TEST_STAFF_INBOX', ''));
            return $inbox !== '' ? $inbox : null;
        }

        $allowed = array_filter(array_map(
            fn ($e) => strtolower(trim($e)),
            explode(',', (string) env('MAIL_TEST_ALLOWED_RECIPIENTS', ''))
        ));
        return in_array(strtolower($user->email), $allowed, true) ? $user->email : null;
    }

    private static function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    /** "de******32@gmail.com" */
    private static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');
        $keep = min(2, max(1, strlen($local) - 2));
        $shown = strlen($local) > 4
            ? substr($local, 0, $keep) . str_repeat('*', max(1, strlen($local) - 2 * $keep)) . substr($local, -$keep)
            : substr($local, 0, 1) . str_repeat('*', max(1, strlen($local) - 1));
        return $shown . '@' . $domain;
    }

    /** Daily housekeeping. */
    public static function prune(): void
    {
        DB::table('two_factor_challenges')->where('created_at', '<', Carbon::now()->subDay())->delete();
    }

    public static function logUnsent(User $user): void
    {
        Log::warning("2FA code not sent for user {$user->id}: no test inbox allowed for this account.");
    }
}

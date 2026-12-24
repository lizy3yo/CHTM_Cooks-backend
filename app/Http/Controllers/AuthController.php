<?php

namespace App\Http\Controllers;

use App\Services\SecurityAudit;
use App\Services\UserSessions;
use App\Services\TwoFactor;
use Illuminate\Http\Request;
use App\Models\User;
use App\Helpers\ClientIp;
use App\Helpers\JwtHelper;
use App\Rules\StrongPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Carbon\Carbon;
use DB;
use App\Services\EmailService;

class AuthController extends Controller
{
    /**
     * Checked against the password when the account is unknown or disabled,
     * so a rejection takes as long as a wrong password (cost 12, like
     * BCRYPT_ROUNDS) and timing does not reveal which accounts exist.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$iKwI76flPIV2BKj/zbPv5uI2SPuaGAl43fxjmHIqOxSh8YCkscALi';

    /** The one answer to forgot-password, whether or not the account exists. */
    private const RESET_LINK_MESSAGE = 'If an account exists for that email, a password reset link has been sent. Check your inbox.';

    /** The one answer to resend-verification, whether or not the account exists. */
    private const VERIFICATION_LINK_MESSAGE = 'If that account still needs verifying, a new verification link has been sent. Check your inbox.';

    /** Reset and verification tokens are emailed in full but stored hashed. */
    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Sends an email after the response has gone out, so how long the answer
     * takes does not reveal whether the account exists. Failures are logged.
     */
    private static function sendAfterResponse(string $what, callable $send): void
    {
        app()->terminating(function () use ($what, $send) {
            try {
                if (!$send()) Log::warning("{$what} email could not be sent.");
            } catch (\Throwable $e) {
                Log::warning("{$what} email failed: " . $e->getMessage());
            }
        });
    }

    /**
     * Helper to generate Access and Refresh tokens for a user.
     *
     * $refreshId: the id the refresh token carries (refresh-token rotation);
     * a new one is issued for the session when not given.
     */
    private function generateTokens(User $user, ?string $sessionId = null, ?string $refreshId = null)
    {
        $payload = [
            'userId' => (string) $user->id,
            'email' => $user->email,
            'role' => $user->role,
        ];
        // Server-side session (UserSessions): Force Logout and idle timeout.
        if ($sessionId) {
            $payload['sid'] = $sessionId;
        }

        // Access token expires in 1h (12h for custodians/instructors)
        $expiresIn = '1h';
        if ($user->role === 'custodian' || $user->role === 'instructor') {
            $expiresIn = '12h';
        }

        $accessToken = JwtHelper::sign($payload, env('JWT_SECRET'), $expiresIn);
        $refreshPayload = $payload;
        if ($sessionId) {
            $refreshPayload['jti'] = $refreshId ?? UserSessions::issueRefreshId($sessionId);
        }
        $refreshToken = JwtHelper::sign($refreshPayload, env('REFRESH_SECRET'), '7d');

        return [
            'accessToken' => $accessToken,
            'refreshToken' => $refreshToken,
        ];
    }

    /**
     * Create a remember me token. $expiresAt keeps the original end when a
     * token is rotated, so "Keep me signed in" ends 30 days after sign-in.
     */
    private function createRememberToken(User $user, Request $request, ?Carbon $expiresAt = null)
    {
        $selector = Str::random(16);
        $validator = Str::random(32);

        $plainToken = $selector . ':' . $validator;
        $tokenHash = Hash::make($validator);
        $expiresAt = $expiresAt ?? Carbon::now()->addDays(UserSessions::REMEMBER_DAYS);

        // Store remember token
        DB::table('remember_tokens')->insert([
            'user_id' => $user->id,
            'token_hash' => $tokenHash,
            'selector' => $selector,
            'device_fingerprint' => md5($request->header('User-Agent', '')),
            'device_name' => $request->header('User-Agent', 'Unknown Device'),
            'ip_address' => ClientIp::of($request),
            'last_used_ip' => ClientIp::of($request),
            'expires_at' => $expiresAt,
            'last_used_at' => Carbon::now(),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        return [
            'plainToken' => $plainToken,
            'expiresAt' => $expiresAt->toIso8601String(),
        ];
    }

    /**
     * Login User
     */
    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required',
            'rememberMe' => 'boolean'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Invalid inputs', 'details' => $validator->errors()], 400);
        }

        $email = strtolower(trim($request->email));

        // Too many rejected attempts on this account (from this address, or
        // from everywhere) recently: refuse without checking the password, so
        // it cannot be guessed by brute force.
        if (SecurityAudit::isLockedOut($email, ClientIp::of($request))) {
            SecurityAudit::recordFailedLogin($email, 'too_many_attempts', $request);
            return response()->json([
                'error' => 'Too many failed sign-in attempts. Please try again later.',
            ], 429);
        }

        $user = User::where('email', $email)->first();

        // The same message (and about the same time, by checking a dummy hash)
        // for every rejection, so it does not reveal which accounts exist; the
        // recorded reason is for the Security page only.
        if (!$user || !$user->is_active) {
            Hash::check((string) $request->password, self::DUMMY_PASSWORD_HASH);
            SecurityAudit::recordFailedLogin($email, $user ? 'account_disabled' : 'user_not_found', $request);
            return response()->json(['error' => 'Invalid credentials'], 401);
        }

        // Check password
        if (!Hash::check($request->password, $user->password)) {
            SecurityAudit::recordFailedLogin($email, 'invalid_password', $request);
            return response()->json(['error' => 'Invalid credentials'], 401);
        }

        // Email verification for students
        if ($user->role === 'student' && !$user->email_verified) {
            SecurityAudit::recordFailedLogin($email, 'email_not_verified', $request);
            return response()->json(['error' => 'Email not verified'], 401);
        }

        // Two-step sign-in (Security page): the password alone is not enough;
        // the sign-in finishes in verifyTwoFactor once the emailed code is entered.
        if (TwoFactor::required($user)) {
            return TwoFactor::begin($user, $request, (bool) $request->rememberMe);
        }

        return $this->completeLogin($user, $request, (bool) $request->rememberMe);
    }

    /**
     * Password (and code, when required) accepted: record the sign-in and
     * issue the session's tokens.
     */
    private function completeLogin(User $user, Request $request, bool $remember)
    {
        // Update last login
        $user->last_login = Carbon::now();
        $user->save();
        SecurityAudit::recordAuth('login', $user, $request);

        // Generate JWTs
        $sessionId = UserSessions::start($user, $request, $remember);
        $tokens = $this->generateTokens($user, $sessionId);

        $response = [
            'success' => true,
            'user' => [
                'id' => (string) $user->id,
                'email' => $user->email,
                'role' => $user->role,
                'firstName' => $user->first_name,
                'lastName' => $user->last_name,
                'profilePhotoUrl' => $user->profile_photo_url,
                'isActive' => $user->is_active,
                'createdAt' => $user->created_at->toIso8601String(),
                'onboardingCompletedAt' => $user->onboarding_completed_at
                    ? $user->onboarding_completed_at->toIso8601String()
                    : null,
                // True for accounts created with a starting password: the app
                // sends them to choose their own before anything else.
                'mustChangePassword' => (bool) $user->must_change_password,
                'sessionIdleTimeoutMinutes' => $remember ? null : UserSessions::idleTimeoutMinutes(),
            ]
        ];

        // Merge student fields if student
        if ($user->role === 'student') {
            $response['user']['studentNumber'] = $user->student_number;
            $response['user']['program'] = $user->program;
            $response['user']['enrollmentStatus'] = $user->enrollment_status;
            $response['user']['yearLevel'] = $user->year_level;
            $response['user']['block'] = $user->block;
            $response['user']['agreedToTerms'] = $user->agreed_to_terms;
            $response['user']['trustScore'] = $user->trust_score;
        }

        $response['accessToken'] = $tokens['accessToken'];
        $response['refreshToken'] = $tokens['refreshToken'];

        // If rememberMe, generate remember_me token
        if ($remember) {
            $rememberToken = $this->createRememberToken($user, $request);
            $response['rememberToken'] = $rememberToken;
        }

        return response()->json($response);
    }

    /**
     * POST /api/auth/2fa/verify — second step of sign-in: the emailed code.
     */
    public function verifyTwoFactor(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'challengeId' => 'required|string|max:64',
            'code' => 'required|string|max:12',
        ]);
        if ($validator->fails()) {
            return response()->json(['error' => 'Enter the 6-digit code.'], 400);
        }

        $result = TwoFactor::verify($request->challengeId, preg_replace('/\D/', '', $request->code), $request);
        if ($result instanceof \Illuminate\Http\JsonResponse) {
            return $result;
        }

        [$user, $remember] = $result;
        return $this->completeLogin($user, $request, $remember);
    }

    /**
     * POST /api/auth/2fa/resend — send a new code for a pending sign-in.
     */
    public function resendTwoFactor(Request $request)
    {
        $validator = Validator::make($request->all(), ['challengeId' => 'required|string|max:64']);
        if ($validator->fails()) {
            return response()->json(['error' => 'Missing sign-in reference.'], 400);
        }
        return TwoFactor::resend($request->challengeId);
    }

    /**
     * Register User (Student)
     */
    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|unique:users,email',
            'password' => 'required|min:8',
            'firstName' => 'required|string|max:100',
            'lastName' => 'required|string|max:100',
            // Self-registration is for students only. Staff accounts are
            // created by a superadmin (UserController::create).
            'role' => 'required|in:student',
            'yearLevel' => 'required_if:role,student|string|nullable',
            'block' => 'required_if:role,student|string|nullable',
            'agreedToTerms' => 'required_if:role,student|boolean'
        ]);

        if ($validator->fails()) {
            return response()->json(['error' => 'Validation failed', 'details' => $validator->errors()], 400);
        }

        $email = strtolower(trim($request->email));

        // Create verification token for student
        $emailVerificationToken = null;
        $emailVerificationExpires = null;
        $emailVerified = false;

        if ($request->role === 'student') {
            $emailVerificationToken = Str::random(40);
            $emailVerificationExpires = Carbon::now()->addHours(24);
        } else {
            // Staff are pre-verified when created (typically by admin, but we support self-registration in local)
            $emailVerified = true;
        }

        $user = User::create([
            'email' => $email,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'first_name' => $request->firstName,
            'last_name' => $request->lastName,
            'is_active' => true,
            'email_verified' => $emailVerified,
            'email_verification_token' => $emailVerificationToken ? self::hashToken($emailVerificationToken) : null,
            'email_verification_expires' => $emailVerificationExpires,
            'year_level' => $request->yearLevel,
            'block' => $request->block,
            'agreed_to_terms' => $request->agreedToTerms ?? false,
            'trust_score' => 100,
        ]);

        // Send verification email to student
        if ($user->role === 'student' && $emailVerificationToken) {
            EmailService::sendVerificationEmail($email, $user->first_name, $emailVerificationToken);
        }

        return response()->json([
            'success' => true,
            'message' => $user->role === 'student' ? 'Registration successful! Please check your email to verify your account.' : 'Registration successful!',
            'requiresEmailVerification' => ($user->role === 'student'),
            'user' => [
                'id' => (string) $user->id,
                'email' => $user->email,
                'role' => $user->role,
                'firstName' => $user->first_name,
                'lastName' => $user->last_name,
            ]
        ], 201);
    }

    /**
     * Get Current User Details
     */
    public function me(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }

        $userResponse = [
            'id' => (string) $user->id,
            'email' => $user->email,
            'role' => $user->role,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
            'profilePhotoUrl' => $user->profile_photo_url,
            'isActive' => $user->is_active,
            'createdAt' => $user->created_at->toIso8601String(),
            // Null until the user finishes/skips the guided tour. Drives the
            // first-run tour for every new or imported account, on any device.
            'onboardingCompletedAt' => $user->onboarding_completed_at
                ? $user->onboarding_completed_at->toIso8601String()
                : null,
            'mustChangePassword' => (bool) $user->must_change_password,
            // Minutes without activity before this session is signed out;
            // null for "Keep me signed in" sessions, which are exempt.
            'sessionIdleTimeoutMinutes' => UserSessions::isRemembered($request->attributes->get('session_id'))
                ? null
                : UserSessions::idleTimeoutMinutes(),
        ];

        if ($user->role === 'student') {
            $userResponse['studentNumber'] = $user->student_number;
            $userResponse['program'] = $user->program;
            $userResponse['enrollmentStatus'] = $user->enrollment_status;
            $userResponse['yearLevel'] = $user->year_level;
            $userResponse['block'] = $user->block;
            $userResponse['agreedToTerms'] = $user->agreed_to_terms;
            $userResponse['trustScore'] = $user->trust_score;
        }

        return response()->json(['user' => $userResponse]);
    }

    /**
     * POST /api/auth/onboarding/complete
     * Marks the guided tour as finished (or skipped) for the signed-in user.
     */
    public function completeOnboarding(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }
        $user->onboarding_completed_at = Carbon::now();
        $user->save();
        return response()->json([
            'onboardingCompletedAt' => $user->onboarding_completed_at->toIso8601String()
        ]);
    }

    /**
     * DELETE /api/auth/onboarding/complete
     * Clears the flag so the tour behaves as it does for a brand-new user.
     */
    public function resetOnboarding(Request $request)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['error' => 'Unauthenticated'], 401);
        }
        $user->onboarding_completed_at = null;
        $user->save();
        return response()->json(['onboardingCompletedAt' => null]);
    }

    /**
     * Refresh JWT Token
     */
    /**
     * The refresh tokens a request may carry, most explicit first: the
     * X-Refresh-Token header, the JSON body's refreshToken, the refresh_token
     * cookie (forwarded by the BFF) and, last, the bearer token.
     *
     * @return list<string>
     */
    private function refreshTokenCandidates(Request $request): array
    {
        return array_values(array_unique(array_filter([
            $request->header('X-Refresh-Token'),
            $request->input('refreshToken'),
            $request->cookie('refresh_token'),
            $request->bearerToken(),
        ], fn ($t) => is_string($t) && $t !== '')));
    }

    /** The payload of the first candidate that is a valid refresh token. */
    private function verifiedRefreshPayload(Request $request): ?array
    {
        foreach ($this->refreshTokenCandidates($request) as $token) {
            if ($payload = JwtHelper::verify($token, (string) env('REFRESH_SECRET'))) {
                return $payload;
            }
        }
        return null;
    }

    public function refresh(Request $request)
    {
        // The BFF sends the access token as the bearer; the refresh token
        // comes from X-Refresh-Token, the body or the refresh_token cookie.
        if (!$this->refreshTokenCandidates($request)) {
            return response()->json(['error' => 'Refresh token missing'], 400);
        }

        $payload = $this->verifiedRefreshPayload($request);

        if (!$payload || !isset($payload['userId'])) {
            return response()->json(['error' => 'Invalid or expired refresh token'], 401);
        }

        $user = User::find($payload['userId']);
        if (!$user || !$user->is_active) {
            return response()->json(['error' => 'User account is inactive or not found'], 401);
        }

        // An ended or idle session cannot be renewed. Renewing is not activity.
        if ($code = UserSessions::check($payload, $user, $request, false)) {
            return response()->json(['error' => UserSessions::message($code), 'code' => $code], 401);
        }

        if (!empty($payload['sid'])) {
            // Each refresh token works once: an already-used one ends the session.
            $refreshId = UserSessions::rotateRefreshId($payload);
            if ($refreshId === null) {
                return response()->json([
                    'error' => UserSessions::message(UserSessions::ENDED),
                    'code' => UserSessions::ENDED,
                ], 401);
            }
            $tokens = $this->generateTokens($user, (string) $payload['sid'], $refreshId);
        } else {
            // Tokens from before sessions were recorded get one now.
            $tokens = $this->generateTokens($user, UserSessions::start($user, $request, false));
        }

        return response()->json([
            'success' => true,
            'accessToken' => $tokens['accessToken'],
            'refreshToken' => $tokens['refreshToken'],
            'user' => [
                'id' => (string) $user->id,
                'email' => $user->email,
                'role' => $user->role,
            ]
        ]);
    }

    /**
     * Auto Login using Remember Me cookie
     */
    public function autoLogin(Request $request)
    {
        // Cookie is sent as remember_me cookie in request cookies
        $rememberTokenStr = $request->cookie('remember_me');
        if (!$rememberTokenStr) {
            $rememberTokenStr = $request->header('X-Remember-Me');
        }

        if (!$rememberTokenStr) {
            return response()->json(['error' => 'Remember token missing'], 400);
        }

        $parts = explode(':', $rememberTokenStr);
        if (count($parts) !== 2) {
            return response()->json(['error' => 'Invalid remember token format'], 400);
        }

        list($selector, $validator) = $parts;

        $tokenDoc = DB::table('remember_tokens')
            ->where('selector', $selector)
            ->where('is_revoked', false)
            ->where('expires_at', '>', Carbon::now())
            ->first();

        if (!$tokenDoc) {
            return response()->json(['error' => 'Remember token invalid or expired'], 401);
        }

        if (!Hash::check($validator, $tokenDoc->token_hash)) {
            // Potential theft attempt! Revoke all tokens for this user
            DB::table('remember_tokens')->where('user_id', $tokenDoc->user_id)->update(['is_revoked' => true]);
            return response()->json(['error' => 'Security breach detected: sessions revoked'], 401);
        }

        $user = User::find($tokenDoc->user_id);
        if (!$user || !$user->is_active) {
            return response()->json(['error' => 'Account inactive or user not found'], 401);
        }

        // Rotate token: delete old one, create new one. It keeps the old
        // end date, so "Keep me signed in" lasts 30 days from the sign-in.
        DB::table('remember_tokens')->where('id', $tokenDoc->id)->delete();
        $expiresAt = Carbon::parse($tokenDoc->expires_at);
        $newRememberToken = $this->createRememberToken($user, $request, $expiresAt);
        SecurityAudit::recordAuth('login', $user, $request);

        // Generate JWT tokens ("Keep me signed in" session, same end date)
        $tokens = $this->generateTokens($user, UserSessions::start($user, $request, true, $expiresAt));

        $userResponse = [
            'id' => (string) $user->id,
            'email' => $user->email,
            'role' => $user->role,
            'firstName' => $user->first_name,
            'lastName' => $user->last_name,
        ];

        return response()->json([
            'success' => true,
            'user' => $userResponse,
            'accessToken' => $tokens['accessToken'],
            'refreshToken' => $tokens['refreshToken'],
            'rememberToken' => $newRememberToken
        ]);
    }

    /**
     * Verify Student Email
     */
    public function verifyEmail(Request $request)
    {
        $token = $request->query('token');
        if (!$token) {
            return response()->json(['error' => 'Verification token missing'], 400);
        }

        $user = User::where('email_verification_token', self::hashToken((string) $token))
            ->where('email_verification_expires', '>', Carbon::now())
            ->first();

        if (!$user) {
            return response()->json(['error' => 'Invalid or expired verification token'], 400);
        }

        $user->email_verified = true;
        $user->email_verification_token = null;
        $user->email_verification_expires = null;
        $user->save();

        EmailService::sendVerificationSuccessEmail($user->email, $user->first_name);

        return response()->json([
            'success' => true,
            'message' => 'Email verified successfully! You can now log in.'
        ]);
    }

    /**
     * Resend verification email
     */
    public function resendVerification(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $email = strtolower(trim($request->email));

        // The same answer whether or not the account exists or is verified.
        $user = User::where('email', $email)->first();
        if ($user && !$user->email_verified) {
            $token = Str::random(40);
            $user->email_verification_token = self::hashToken($token);
            $user->email_verification_expires = Carbon::now()->addHours(24);
            $user->save();

            $firstName = (string) $user->first_name;
            self::sendAfterResponse('Verification', fn () => EmailService::sendVerificationEmail($email, $firstName, $token));
        }

        return response()->json(['success' => true, 'message' => self::VERIFICATION_LINK_MESSAGE]);
    }

    /**
     * Forgot password
     */
    public function forgotPassword(Request $request)
    {
        $request->validate(['email' => 'required|email']);
        $email = strtolower(trim($request->email));

        // The same answer whether or not the account exists. The base staff
        // accounts get no link: whoever owns that inbox could take them over.
        $user = User::where('email', $email)->first();
        if ($user && !User::isBaseStaffEmail($email)) {
            $token = Str::random(40);
            $user->password_reset_token = self::hashToken($token);
            $user->password_reset_expires = Carbon::now()->addHours(1);
            $user->save();

            $firstName = (string) $user->first_name;
            self::sendAfterResponse('Password reset', fn () => EmailService::sendPasswordResetEmail($email, $firstName, $token));
        }

        return response()->json(['success' => true, 'message' => self::RESET_LINK_MESSAGE]);
    }

    /**
     * Reset password
     */
    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'token' => 'required|string|max:255',
            // Same rule as changing the password from the profile.
            'password' => ['required', 'string', StrongPassword::rule()],
        ], [], ['password' => 'new password']);

        if ($validator->fails()) {
            return response()->json([
                'error' => $validator->errors()->first(),
                'details' => $validator->errors(),
            ], 400);
        }

        $user = User::where('password_reset_token', self::hashToken((string) $request->token))
            ->where('password_reset_expires', '>', Carbon::now())
            ->first();

        if (!$user) {
            return response()->json(['error' => 'Invalid or expired reset token'], 400);
        }

        $user->password = Hash::make($request->password);
        $user->password_reset_token = null;
        $user->password_reset_expires = null;
        // The person has just chosen their own password.
        $user->must_change_password = false;
        $user->save();

        // Whoever had the old password is signed out everywhere, including
        // "Keep me signed in" devices.
        UserSessions::revokeAll($user, 'password_reset');

        $email = $user->email;
        $firstName = (string) $user->first_name;
        self::sendAfterResponse('Password reset confirmation', fn () => EmailService::sendPasswordResetSuccessEmail($email, $firstName));

        return response()->json(['success' => true, 'message' => 'Password has been reset successfully! You can now log in.']);
    }

    /**
     * Logout User
     */
    public function logout(Request $request)
    {
        // Not behind jwt.auth, so an expired access token can still sign out:
        // the session comes from a valid access token, else from a valid
        // refresh token (X-Refresh-Token, body refreshToken or the
        // refresh_token cookie). Always answers 200 so the BFF clears cookies.
        $payload = null;
        if ($access = $request->bearerToken()) {
            $payload = JwtHelper::verify($access, (string) env('JWT_SECRET'));
        }
        $payload = $payload ?: $this->verifiedRefreshPayload($request);

        $user = $payload && isset($payload['userId']) ? User::find($payload['userId']) : null;
        if ($user && !empty($payload['sid'])) {
            UserSessions::revoke((string) $payload['sid'], 'signed_out');
        }

        // Revoke the remember token from database if it's sent (and genuine)
        $rememberTokenStr = $request->cookie('remember_me') ?: $request->header('X-Remember-Me');
        if (is_string($rememberTokenStr) && $rememberTokenStr !== '') {
            $parts = explode(':', $rememberTokenStr);
            if (count($parts) === 2) {
                $row = DB::table('remember_tokens')->where('selector', $parts[0])->first();
                if ($row && Hash::check($parts[1], $row->token_hash)) {
                    DB::table('remember_tokens')->where('id', $row->id)->delete();
                    $user = $user ?: User::find($row->user_id);
                }
            }
        }

        if ($user) {
            SecurityAudit::recordAuth('logout', $user, $request);
        }

        // Revoke remember tokens for user if requested
        if ($user && $request->input('userId')) {
            DB::table('remember_tokens')->where('user_id', $user->id)->delete();
        }

        return response()->json([
            'success' => true,
            'message' => 'Logged out successfully'
        ]);
    }
}

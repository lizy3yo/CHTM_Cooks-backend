<?php

namespace Tests\Feature;

use App\Helpers\ClientIp;
use App\Helpers\JwtHelper;
use App\Http\Middleware\JwtAuthenticate;
use App\Models\User;
use App\Services\EmailService;
use App\Services\SystemSettings;
use App\Services\UserSessions;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Sign-in hardening: BFF trust, rate limits, lockout, reset tokens, refresh
 * rotation, sign-out with an expired token, session lifetime, seeding.
 */
class AuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'Y6j3KOY25j9xxe2dQ88g3qFxP5rYKKsLz6jt0KRJqcE=';
    private const BFF = 'test-bff-shared-secret-0123456789';
    private const STRONG = 'N3w-Passw0rd!';

    protected function setUp(): void
    {
        parent::setUp();
        if (!env('API_ENCRYPTION_KEY')) {
            putenv('API_ENCRYPTION_KEY=' . self::KEY);
        }
    }

    private function key(): string
    {
        return base64_decode(env('API_ENCRYPTION_KEY', self::KEY));
    }

    private function encrypt(array $body): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt(json_encode((object) $body), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        return ['payload' => base64_encode($cipher), 'iv' => base64_encode($iv), 'tag' => base64_encode($tag), 'timestamp' => time()];
    }

    private function decrypt($response): array
    {
        $data = $response->json();
        if (!isset($data['payload'])) return $data ?? [];
        $plain = openssl_decrypt(base64_decode($data['payload']), 'aes-256-gcm', $this->key(), OPENSSL_RAW_DATA,
            base64_decode($data['iv']), base64_decode($data['tag']));
        return json_decode($plain, true);
    }

    private function send(string $uri, array $body, array $headers = [])
    {
        return $this->postJson($uri, $this->encrypt($body), $headers);
    }

    /** Headers the BFF sends for a browser at $ip. */
    private function viaBff(string $ip): array
    {
        config(['services.bff.shared_secret' => self::BFF]);
        return ['X-BFF-Secret' => self::BFF, 'X-Client-IP' => $ip];
    }

    private function user(array $attrs = []): User
    {
        return User::factory()->create($attrs + [
            'role' => 'custodian', 'is_active' => true, 'email_verified' => true,
            'password' => Hash::make('Old-Passw0rd!'),
        ]);
    }

    private function login(User $user, array $headers = [], bool $remember = false): array
    {
        $res = $this->send('/api/auth/login', ['email' => $user->email, 'password' => 'Old-Passw0rd!', 'rememberMe' => $remember], $headers);
        $res->assertStatus(200);
        return $this->decrypt($res);
    }

    /** Sets an environment variable for env() and returns a restore callback. */
    private function setEnv(string $name, string $value): \Closure
    {
        $old = getenv($name);
        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
        return function () use ($name, $old) {
            if ($old === false) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv("{$name}={$old}");
                $_ENV[$name] = $_SERVER[$name] = $old;
            }
        };
    }

    public function test_client_ip_header_is_trusted_only_with_the_bff_secret(): void
    {
        $make = fn (array $headers) => Request::create('/api/x', 'GET', [], [], [], array_merge(
            ['REMOTE_ADDR' => '10.0.0.1'],
            collect($headers)->mapWithKeys(fn ($v, $k) => ['HTTP_' . strtoupper(str_replace('-', '_', $k)) => $v])->all()
        ));

        config(['services.bff.shared_secret' => '']);
        $this->assertSame('10.0.0.1', ClientIp::of($make(['X-Client-IP' => '1.2.3.4', 'X-BFF-Secret' => 'anything'])));

        config(['services.bff.shared_secret' => self::BFF]);
        $this->assertSame('10.0.0.1', ClientIp::of($make(['X-Client-IP' => '1.2.3.4'])));
        $this->assertSame('10.0.0.1', ClientIp::of($make(['X-Client-IP' => '1.2.3.4', 'X-BFF-Secret' => 'wrong'])));
        $this->assertSame('1.2.3.4', ClientIp::of($make(['X-Client-IP' => '1.2.3.4', 'X-BFF-Secret' => self::BFF])));
    }

    public function test_multipart_requests_need_the_bff_secret_once_configured(): void
    {
        config(['services.bff.shared_secret' => self::BFF]);
        $this->send('/api/auth/login', [])->assertStatus(400); // JSON is unaffected

        $this->call('POST', '/api/auth/login', ['email' => 'a@b.c'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'HTTP_ACCEPT' => 'application/json'])
            ->assertStatus(401);
        $this->call('POST', '/api/auth/login', ['email' => 'a@b.c'], [], [], ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_BFF_SECRET' => self::BFF])
            ->assertStatus(400);
    }

    public function test_login_is_rate_limited_per_client_ip(): void
    {
        // A shared campus address has room for a whole section signing in...
        for ($i = 0; $i < 90; $i++) {
            $this->send('/api/auth/login', ['email' => "nobody{$i}@x.test", 'password' => 'x'], $this->viaBff('5.5.5.5'))->assertStatus(401);
        }
        // ...but not more than that in a minute.
        $res = $this->send('/api/auth/login', ['email' => 'nobody@x.test', 'password' => 'x'], $this->viaBff('5.5.5.5'));
        $res->assertStatus(429);
        $this->assertSame('RATE_LIMITED', $this->decrypt($res)['code']);

        // Another browser behind the same BFF is not affected.
        $this->send('/api/auth/login', ['email' => 'nobody@x.test', 'password' => 'x'], $this->viaBff('6.6.6.6'))->assertStatus(401);
    }

    public function test_one_account_gets_few_tries_per_minute_from_one_address(): void
    {
        // The lockout (5 failures) stops guessing at one account long before
        // the per-account rate limit; a shared address does not matter.
        for ($i = 0; $i < 5; $i++) {
            $this->send('/api/auth/login', ['email' => 'target@x.test', 'password' => "guess{$i}"], $this->viaBff('3.3.3.3'))->assertStatus(401);
        }
        $this->send('/api/auth/login', ['email' => 'target@x.test', 'password' => 'guess'], $this->viaBff('3.3.3.3'))->assertStatus(429);
        // A classmate on the same network is not affected.
        $this->send('/api/auth/login', ['email' => 'other@x.test', 'password' => 'x'], $this->viaBff('3.3.3.3'))->assertStatus(401);
    }

    public function test_lockout_is_per_account_and_address_with_a_looser_account_cap(): void
    {
        $user = $this->user();
        for ($i = 0; $i < 5; $i++) {
            $this->send('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'], $this->viaBff('7.7.7.7'))->assertStatus(401);
        }
        $this->send('/api/auth/login', ['email' => $user->email, 'password' => 'Old-Passw0rd!'], $this->viaBff('7.7.7.7'))->assertStatus(429);
        // The owner elsewhere still signs in.
        $this->login($user, $this->viaBff('8.8.8.8'));

        // 20 failures spread over many addresses lock the account everywhere.
        for ($i = 0; $i < 20; $i++) {
            DB::table('failed_login_attempts')->insert([
                'ip' => "9.9.9.{$i}", 'email' => $user->email, 'reason' => 'invalid_password', 'risk' => 'medium', 'occurred_at' => Carbon::now(),
            ]);
        }
        $this->send('/api/auth/login', ['email' => $user->email, 'password' => 'Old-Passw0rd!'], $this->viaBff('4.4.4.4'))->assertStatus(429);
    }

    public function test_forgot_password_is_generic_and_stores_a_hashed_token(): void
    {
        $user = $this->user();
        $known = $this->decrypt($this->send('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(200));
        $unknown = $this->decrypt($this->send('/api/auth/forgot-password', ['email' => 'nobody@x.test'])->assertStatus(200));

        $this->assertSame($known, $unknown);
        $this->assertArrayNotHasKey('debug_token', $known);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $user->fresh()->password_reset_token);

        $resend = $this->decrypt($this->send('/api/auth/resend-verification', ['email' => 'nobody@x.test'])->assertStatus(200));
        $this->assertArrayNotHasKey('debug_token', $resend);
    }

    public function test_reset_uses_the_strong_rule_hashed_tokens_and_ends_every_session(): void
    {
        $user = $this->user();
        $this->login($user, [], true);
        $this->assertSame(1, DB::table('remember_tokens')->where('user_id', $user->id)->count());

        // A plaintext token from before hashing no longer matches.
        $user->forceFill(['password_reset_token' => 'plain-old-token', 'password_reset_expires' => Carbon::now()->addHour()])->save();
        $this->send('/api/auth/reset-password', ['token' => 'plain-old-token', 'password' => self::STRONG])->assertStatus(400);

        $user->forceFill(['password_reset_token' => hash('sha256', 'emailed-token')])->save();
        $this->send('/api/auth/reset-password', ['token' => 'emailed-token', 'password' => 'weakpassword'])->assertStatus(400);
        $this->send('/api/auth/reset-password', ['token' => 'emailed-token', 'password' => self::STRONG])->assertStatus(200);

        $user->refresh();
        $this->assertTrue(Hash::check(self::STRONG, $user->password));
        $this->assertNull($user->password_reset_token);
        $this->assertNotNull($user->sessions_revoked_at);
        $this->assertSame(0, DB::table('user_sessions')->where('user_id', $user->id)->whereNull('revoked_at')->count());
        $this->assertSame(0, DB::table('remember_tokens')->where('user_id', $user->id)->count());
    }

    public function test_refresh_rotates_and_reuse_ends_the_session(): void
    {
        $user = $this->user();
        $first = $this->login($user);

        // As the BFF sends it: access token as bearer, refresh token in X-Refresh-Token.
        $res = $this->send('/api/auth/refresh', [], [
            'Authorization' => 'Bearer ' . $first['accessToken'],
            'X-Refresh-Token' => $first['refreshToken'],
        ])->assertStatus(200);
        $second = $this->decrypt($res);
        $this->assertNotSame($first['refreshToken'], $second['refreshToken']);

        // The refresh_token cookie works too.
        $third = $this->decrypt($this->withCredentials()->withUnencryptedCookie('refresh_token', $second['refreshToken'])
            ->send('/api/auth/refresh', [], ['Authorization' => 'Bearer ' . $first['accessToken']])->assertStatus(200));

        // Reusing a replaced token after the grace period ends the session.
        $this->travel(31)->seconds();
        $this->send('/api/auth/refresh', [], ['X-Refresh-Token' => $first['refreshToken']])->assertStatus(401);
        $this->send('/api/auth/refresh', [], ['X-Refresh-Token' => $third['refreshToken']])->assertStatus(401);
        $this->assertSame('refresh_reuse', DB::table('user_sessions')->where('user_id', $user->id)->value('revoked_reason'));
    }

    public function test_logout_with_an_expired_access_token_still_ends_the_session(): void
    {
        $user = $this->user();
        $tokens = $this->login($user);

        $this->send('/api/auth/logout', [], [
            'Authorization' => 'Bearer expired.or.invalid',
            'X-Refresh-Token' => $tokens['refreshToken'],
        ])->assertStatus(200);

        $this->assertSame('signed_out', DB::table('user_sessions')->where('user_id', $user->id)->value('revoked_reason'));
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer ' . $tokens['accessToken']])->assertStatus(401);
    }

    public function test_keep_me_signed_in_sessions_end_after_thirty_days(): void
    {
        $user = $this->user();
        $tokens = $this->login($user, [], true);
        $this->getJson('/api/auth/me', ['Authorization' => 'Bearer ' . $tokens['accessToken']])->assertStatus(200);

        $this->travel(UserSessions::REMEMBER_DAYS)->days();
        $this->travel(1)->minutes();
        $payload = ['userId' => $user->id, 'sid' => DB::table('user_sessions')->where('user_id', $user->id)->value('id'), 'iat' => time()];
        $this->assertSame(UserSessions::ENDED, UserSessions::check($payload, $user, Request::create('/'), false));
    }

    public function test_two_factor_verify_respects_the_lockout_and_resend_keeps_attempts(): void
    {
        $user = $this->user();
        DB::table('two_factor_challenges')->insert([
            'id' => 'challenge-1', 'user_id' => $user->id, 'code_hash' => Hash::make('123456'), 'remember' => false,
            'attempts' => 3, 'sends' => 1, 'ip_address' => '127.0.0.1', 'expires_at' => Carbon::now()->addMinutes(10),
            'last_sent_at' => Carbon::now()->subMinutes(2), 'created_at' => Carbon::now()->subMinutes(2),
        ]);

        $this->send('/api/auth/2fa/resend', ['challengeId' => 'challenge-1'])->assertStatus(200);
        $this->assertSame(3, (int) DB::table('two_factor_challenges')->where('id', 'challenge-1')->value('attempts'));

        for ($i = 0; $i < 5; $i++) {
            DB::table('failed_login_attempts')->insert([
                'ip' => '127.0.0.1', 'email' => $user->email, 'reason' => 'invalid_password', 'risk' => 'medium', 'occurred_at' => Carbon::now(),
            ]);
        }
        $this->send('/api/auth/2fa/verify', ['challengeId' => 'challenge-1', 'code' => '000000'])->assertStatus(429);
    }

    public function test_two_factor_skips_only_the_base_staff_accounts(): void
    {
        SystemSettings::put(SystemSettings::SECURITY, ['require2FA' => true], null);

        foreach (User::BASE_STAFF_EMAILS as $email) {
            $this->assertArrayHasKey('accessToken', $this->login($this->user(['email' => $email])), $email);
        }

        $other = $this->login($this->user(['email' => 'real.superadmin@gmail.com', 'role' => 'superadmin']));
        $this->assertTrue($other['twoFactorRequired']);
        $this->assertArrayNotHasKey('accessToken', $other);
    }

    public function test_base_staff_accounts_are_never_emailed_or_reset_by_email(): void
    {
        $sent = fn () => collect(Mail::mailer()->getSymfonyTransport()->messages())
            ->map(fn ($m) => $m->getEnvelope()->getRecipients()[0]->getAddress())->all();

        foreach (User::BASE_STAFF_EMAILS as $email) {
            $user = $this->user(['email' => $email]);
            $this->send('/api/auth/forgot-password', ['email' => strtoupper($email)])->assertStatus(200);
            $this->assertNull($user->fresh()->password_reset_token, $email);
            EmailService::sendPasswordResetSuccessEmail($email, 'Staff');
        }
        $this->assertSame([], $sent());

        $real = $this->user(['email' => 'real.staff@gmail.com']);
        $this->send('/api/auth/forgot-password', ['email' => $real->email])->assertStatus(200);
        $this->assertNotNull($real->fresh()->password_reset_token);
        $this->assertSame(['real.staff@gmail.com'], $sent());
    }

    public function test_ai_chat_treats_revoked_tokens_as_guests_and_throttles_guests(): void
    {
        $user = $this->user();
        $tokens = $this->login($user);
        $request = fn () => Request::create('/api/ai-chat', 'POST', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokens['accessToken']]);

        $this->assertSame($user->id, JwtAuthenticate::optionalUser($request())?->id);
        UserSessions::revokeAll($user, 'forced_by_admin');
        $this->assertNull(JwtAuthenticate::optionalUser($request()));

        // Invalid bodies are refused before any model call, but still count.
        for ($i = 0; $i < 10; $i++) {
            $this->send('/api/ai-chat', ['messages' => []])->assertStatus(422);
        }
        $this->send('/api/ai-chat', ['messages' => []])->assertStatus(429);
    }

    public function test_jwt_secrets_must_be_long_and_different(): void
    {
        $restore = $this->setEnv('REFRESH_SECRET', (string) env('JWT_SECRET'));
        try {
            $this->expectException(\RuntimeException::class);
            JwtHelper::sign(['userId' => 1], (string) env('JWT_SECRET'));
        } finally {
            $restore();
        }
    }

    private function runSeeder(): void
    {
        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->run();
    }

    public function test_seeder_keeps_existing_passwords_and_needs_a_password_in_production(): void
    {
        $restoreReal = $this->setEnv('SEED_REAL_DATA', 'false');
        $restoreSeed = $this->setEnv('SEED_ADMIN_PASSWORD', '');
        try {
            $mine = $this->user(['email' => 'superadmin@gmail.com', 'role' => 'superadmin', 'password' => Hash::make('Mine-Passw0rd!')]);
            $this->runSeeder();
            $this->assertTrue(Hash::check('Mine-Passw0rd!', $mine->fresh()->password));
            $this->assertTrue(User::where('email', 'admin@gmail.com')->exists());

            User::where('email', '!=', 'superadmin@gmail.com')->delete();
            $this->app['env'] = 'production';
            $this->runSeeder();
            $this->assertFalse(User::where('email', 'admin@gmail.com')->exists());

            $restoreSeed();
            $restoreSeed = $this->setEnv('SEED_ADMIN_PASSWORD', 'Seed-Passw0rd!');
            $this->runSeeder();
            $admin = User::where('email', 'admin@gmail.com')->firstOrFail();
            $this->assertTrue(Hash::check('Seed-Passw0rd!', $admin->password));
            $this->assertTrue((bool) $admin->must_change_password);
        } finally {
            $this->app['env'] = 'testing';
            $restoreSeed();
            $restoreReal();
        }
    }
}

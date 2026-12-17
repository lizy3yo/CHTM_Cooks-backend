<?php

namespace App\Helpers;

use Illuminate\Http\Request;

/**
 * The address of the person making the request.
 *
 * Browsers reach this API through the frontend server (the BFF), so
 * $request->ip() is that server's address. The BFF overwrites X-Client-IP with
 * the browser's address on every proxied call (any value the browser sent is
 * discarded there). It is honoured only when the request also carries the
 * shared secret (X-BFF-Secret = BFF_SHARED_SECRET), so a caller reaching the
 * API directly cannot choose its own address.
 */
class ClientIp
{
    public static function of(Request $request): ?string
    {
        if (self::isFromBff($request)) {
            $forwarded = trim((string) $request->header('X-Client-IP', ''));
            if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP)) {
                return $forwarded;
            }
        }
        return $request->ip();
    }

    /** True when BFF_SHARED_SECRET is set. */
    public static function bffSecretConfigured(): bool
    {
        return (string) config('services.bff.shared_secret', '') !== '';
    }

    /** True when the request carries the configured BFF secret. */
    public static function isFromBff(Request $request): bool
    {
        $secret = (string) config('services.bff.shared_secret', '');
        if ($secret === '') return false;
        $sent = $request->header('X-BFF-Secret');
        return is_string($sent) && $sent !== '' && hash_equals($secret, $sent);
    }

    /** True when $ip is $rule (a single address) or inside it (IPv4 CIDR). */
    public static function matches(string $ip, string $rule): bool
    {
        $rule = trim($rule);
        if ($rule === '') return false;
        if (!str_contains($rule, '/')) return $ip === $rule;

        [$subnet, $bits] = explode('/', $rule, 2);
        $bits = (int) $bits;
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);
        if ($ipLong === false || $subnetLong === false || $bits < 0 || $bits > 32) return false;
        if ($bits === 0) return true;
        $mask = -1 << (32 - $bits);
        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}

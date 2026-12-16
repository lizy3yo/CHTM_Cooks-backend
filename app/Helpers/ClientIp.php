<?php

namespace App\Helpers;

use Illuminate\Http\Request;

/**
 * The address of the person making the request.
 *
 * Browsers reach this API through the frontend server (the BFF), so
 * $request->ip() is that server's address. The BFF overwrites X-Client-IP with
 * the browser's address on every proxied call (any value the browser sent is
 * discarded there), so it is used when it holds a valid IP.
 */
class ClientIp
{
    public static function of(Request $request): ?string
    {
        $forwarded = trim((string) $request->header('X-Client-IP', ''));
        if ($forwarded !== '' && filter_var($forwarded, FILTER_VALIDATE_IP)) {
            return $forwarded;
        }
        return $request->ip();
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

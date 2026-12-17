<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Small JSON settings documents stored by key in system_settings.
 *
 * Each document has defaults in code: stored values are merged over them, so
 * a setting added later reads its default until someone saves it. Reads are
 * cached briefly because the blocked-IP check runs on every request.
 */
class SystemSettings
{
    public const SECURITY = 'security';
    public const BORROWING = 'borrowing';

    private const CACHE_SECONDS = 60;

    /** @return array<string, mixed> */
    public static function defaults(string $key): array
    {
        return match ($key) {
            self::SECURITY => [
                'blockedIPs' => [],
                'require2FA' => false,
                'sessionTimeoutMinutes' => 30,
            ],
            // Matches what the app already did without stored settings:
            // walk-ins allowed up to 30 days, student bookings up to 2 days ahead.
            self::BORROWING => [
                'maxStandardDays' => 30,
                'maxAdvanceDays' => 7,
                'allowExtendedBorrowing' => false,
                'maxExtendedDays' => 30,
                'requireExtendedJustification' => true,
                'requireExtendedApproval' => true,
                'maxExtendedItemsPerStudent' => 5,
                'allowedExtendedReasons' => [],
            ],
            default => [],
        };
    }

    /** @return array{value: array<string, mixed>, updatedAt: ?string} */
    public static function get(string $key): array
    {
        return Cache::remember(self::cacheKey($key), self::CACHE_SECONDS, function () use ($key) {
            $row = DB::table('system_settings')->where('key', $key)->first();
            $stored = $row ? (json_decode($row->value, true) ?: []) : [];
            return [
                'value' => array_merge(self::defaults($key), array_intersect_key($stored, self::defaults($key))),
                'updatedAt' => $row?->updated_at ? Carbon::parse($row->updated_at)->toIso8601String() : null,
            ];
        });
    }

    /** @param array<string, mixed> $value */
    public static function put(string $key, array $value, ?int $userId): array
    {
        $merged = array_merge(self::get($key)['value'], array_intersect_key($value, self::defaults($key)));
        $now = Carbon::now();

        $exists = DB::table('system_settings')->where('key', $key)->exists();
        if ($exists) {
            DB::table('system_settings')->where('key', $key)->update([
                'value' => json_encode($merged),
                'updated_by' => $userId,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('system_settings')->insert([
                'key' => $key,
                'value' => json_encode($merged),
                'updated_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Cache::forget(self::cacheKey($key));
        return self::get($key);
    }

    private static function cacheKey(string $key): string
    {
        return 'system_settings:' . $key;
    }
}

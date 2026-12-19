<?php

namespace App\Helpers;

use Carbon\Carbon;

/**
 * Dates from query strings: an unreadable value is treated as not given,
 * instead of a 500 from Carbon.
 */
class SafeDate
{
    public static function parse(mixed $value): ?Carbon
    {
        if ($value === null || $value === '' || !is_scalar($value)) {
            return null;
        }
        try {
            return Carbon::parse((string) $value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}

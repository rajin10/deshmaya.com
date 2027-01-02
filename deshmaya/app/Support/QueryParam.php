<?php

namespace App\Support;

/**
 * Safe reads of dashboard URL query values.
 *
 * A crafted link such as ?q[]=x makes request()->query('q') an
 * array; casting that to string raises "Array to string
 * conversion", which Laravel turns into a 500 page. Anything
 * that is not a plain string (or a plain integer string for
 * int()) falls back to the default instead, so a bad link
 * behaves like no filter at all.
 */
class QueryParam
{
    public static function string(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : $default;
    }

    public static function int(mixed $value, int $default = 0): int
    {
        if (is_int($value)) {
            return $value;
        }

        // V189: " 2 " link e page filter hariye jeto.
        // V190: NBSP-padded copy-paste link eo same.
        // Cap the length so a huge crafted number cannot overflow.
        $value = is_string($value)
            ? TextGuard::unicodeTrim($value) : $value;

        return is_string($value) && preg_match('/^-?\d{1,18}$/', $value) === 1
            ? (int) $value
            : $default;
    }
}

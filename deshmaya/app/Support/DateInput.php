<?php

namespace App\Support;

use Closure;

/**
 * Strict date validation for dashboard forms (V87).
 *
 * Laravel's plain `date` rule accepts anything strtotime() can
 * read, so "2026-02-31" silently rolls over to 3 March and
 * free text like "tomorrow" or "next friday" is stored as a
 * different day than the one typed. The browser date and
 * datetime-local inputs always send Y-m-d / Y-m-d\TH:i, so
 * accept exactly that shape and require a real calendar day
 * (checkdate) and a real clock time.
 */
class DateInput
{
    /**
     * V105: datetime-local form value Dhaka wall-clock; app
     * timezone UTC. Dhaka hishebe parse kore UTC string dao,
     * khali hole null. Sob due-date path ekhanei asbe.
     */
    public static function dueAtUtc(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return \Illuminate\Support\Carbon::parse($value, 'Asia/Dhaka')
            ->setTimezone('UTC')->format('Y-m-d H:i:s');
    }

    /** Validation rule for a date-only input (type="date"). */
    public static function day(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            // V109/V110: year typo (0999 ba 2099/9999) checkdate
            // pass kore save hoto; kichu column TIMESTAMP
            // (2038 porjonto) — 9999 dile DB 500. 2000-2037.
            if (! is_string($value)
                || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
                || (int) $m[1] < 2000 || (int) $m[1] > 2037
                || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $fail('The :attribute must be a real date.');
            }
        };
    }

    /**
     * V134: legacy stored date (1999/2040) unchanged pathale
     * cholbe — note/status-only save date validation e atke
     * jeto. Bodlale strict day() rule-i cholbe.
     */
    public static function dayOrSame(?string $stored): Closure
    {
        $day = self::day();

        return function (string $attribute, mixed $value, Closure $fail) use ($day, $stored): void {
            if ($stored !== null && $value === $stored) {
                return;
            }
            $day($attribute, $value, $fail);
        };
    }

    /** Validation rule for a datetime-local input. */
    public static function moment(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            // V110: moment() te year bound chilo na — due_at
            // 0999/2040 TIMESTAMP column e 500 crash korto.
            if (! is_string($value)
                || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $value, $m)
                || (int) $m[1] < 2000 || (int) $m[1] > 2037
                || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                || (int) $m[4] > 23 || (int) $m[5] > 59
                || (isset($m[6]) && (int) $m[6] > 59)) {
                $fail('The :attribute must be a real date and time.');
            }
        };
    }
}

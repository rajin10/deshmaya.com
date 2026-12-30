<?php

namespace App\Support;

/**
 * V113: shared visible-text + name-key guard. Age Sales e
 * invisibleOnly chilo, OM/BD/Quality te chilo na — NBSP/ZWSP
 * sudhu lekha blank row save hoto. Norm key o alada alada
 * chilo, NBSP/ZWSP variant merge split korto.
 */
class TextGuard
{
    /** Sudhu invisible char (NBSP/ZWSP/Cf) lekha na. */
    public static function invisibleOnly(?string $value): bool
    {
        if ($value === null) {
            return false;
        }
        $visible = preg_replace(
            '/[\s\p{Z}\p{Cf}]+/u', '', $value);

        return $visible === '' || $visible === null;
    }

    /** V125: "---"/"..." blank-looking row save hoto. */
    public static function letterOrDigit(): \Closure
    {
        return function ($attribute, $value, $fail) {
            if (is_string($value) && trim($value) !== ''
                && ! preg_match('/[\p{L}\p{N}]/u', $value)) {
                $fail('Write a real name with letters or numbers.');
            }
        };
    }

    /** Validation rule: visible lekha lagbei. */
    public static function visible(): \Closure
    {
        return function ($attribute, $value, $fail) {
            if (is_string($value) && self::invisibleOnly($value)) {
                $fail('Write something visible.');
            }
        };
    }

    /**
     * Compare key: Cf bad, sob Unicode space ek space,
     * choto hater. "United\u{00A0}Kingdom" ar
     * "united  kingdom" ek key.
     */
    public static function normKey(?string $value): string
    {
        $text = (string) $value;
        $text = preg_replace('/\p{Cf}/u', '', $text) ?? $text;
        $text = preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? $text;

        return mb_strtolower(trim($text));
    }
}

<?php

namespace App\Support;

/**
 * V100: one shared phone/email detector for the BD workspace.
 * Before, the controller check and the page mask had separate
 * regex lists and both missed bullet/en-dash/star/pipe separated
 * phones, zero-width splits, Devanagari digits and "john at
 * gmail dot com" — buyer contact leaked to every BD user.
 * Dates, times and prices must still pass.
 */
class ContactGuard
{
    /** Convert look-alike digits/marks to ASCII, drop zero-width. */
    public static function normalize(string $text): string
    {
        // V102: fullwidth letters, mathematical/circled digits
        // bypass korto (ｊｏｈｎ＠…, ⓪①⑦…). NFKC thakle sob
        // compatibility form ASCII hoy; na thakle niche manual
        // map fullwidth + circled/mathematical digit dhore.
        if (class_exists(\Normalizer::class)) {
            $folded = \Normalizer::normalize($text, \Normalizer::FORM_KC);
            if (is_string($folded)) {
                $text = $folded;
            }
        }
        // V102: sudhu listed zero-width na, sob Unicode format
        // char (Cf: U+2060 word joiner, U+061C, tag char…)
        // bad — egulo diye digit/email split kore lukano jeto.
        $stripped = preg_replace('/\p{Cf}/u', '', $text);
        if (is_string($stripped)) {
            $text = $stripped;
        }
        $map = ['＠' => '@', '．' => '.', '＋' => '+',
            '－' => '-', '／' => '/', '，' => ',', '：' => ':',
            '（' => '(', '）' => ')', "\u{3000}" => ' '];
        // Fullwidth letters (manual fallback, ext-intl chara).
        for ($i = 0; $i < 26; $i++) {
            $map[mb_chr(0xFF21 + $i, 'UTF-8')] = chr(65 + $i);
            $map[mb_chr(0xFF41 + $i, 'UTF-8')] = chr(97 + $i);
        }
        // Circled digits: ⓪ U+24EA, ①-⑨ U+2460 theke.
        $map[mb_chr(0x24EA, 'UTF-8')] = '0';
        for ($i = 1; $i <= 9; $i++) {
            $map[mb_chr(0x2460 + $i - 1, 'UTF-8')] = (string) $i;
        }
        // Digit blocks: Bengali, Arabic-Indic, Eastern Arabic,
        // Devanagari, Gurmukhi, Gujarati, Oriya, Tamil, Telugu,
        // Kannada, Malayalam, Thai, Lao, Myanmar, Khmer,
        // fullwidth, mathematical (bold/double-struck/sans/
        // sans-bold/monospace).
        foreach ([0x09E6, 0x0660, 0x06F0, 0x0966, 0x0A66, 0x0AE6,
            0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0E50,
            0x0ED0, 0x1040, 0x17E0, 0xFF10, 0x1D7CE, 0x1D7D8,
            0x1D7E2, 0x1D7EC, 0x1D7F6] as $zero) {
            for ($i = 0; $i <= 9; $i++) {
                $map[mb_chr($zero + $i, 'UTF-8')] = (string) $i;
            }
        }
        $text = strtr($text, $map);
        // "john[at]gmail.com" / "john at gmail dot com" -> email.
        // Word form only with a real domain after it, so
        // "meet at 10 dot 30" / "price at Dhaka" stay normal text.
        $text = preg_replace(
            '/([\w.+-]+)\s*(?:\[\s*at\s*\]|\(\s*at\s*\)|\{\s*at\s*\})\s*/i',
            '$1@',
            $text
        );
        $text = preg_replace(
            '/([\w.+-]+)\s+at\s+([\w-]+)\s+(?:dot|\.)\s*([a-z]{2,})/i',
            '$1@$2.$3',
            $text
        );
        // V101: "john at gmail.com" ar "john @ gmail dot com"
        // bypass hoto. Domain letter diye shuru, TLD letter —
        // "meet at 10.30" normal text ei thake.
        $text = preg_replace(
            '/([\w.+-]+)\s+at\s+([a-z][\w-]*)\.([a-z]{2,})/i',
            '$1@$2.$3',
            $text
        );
        $text = preg_replace(
            '/([\w.+-]+)\s*@\s*([a-z][\w-]*)\s+dot\s+([a-z]{2,})/i',
            '$1@$2.$3',
            $text
        );
        $text = preg_replace(
            '/([\w-]+)\s*(?:\[\s*dot\s*\]|\(\s*dot\s*\))\s*([a-z]{2,})/i',
            '$1.$2',
            $text
        );

        return $text;
    }

    /** Text with dates/times removed so they never look like phones. */
    private static function clean(string $text): string
    {
        $text = self::normalize($text);

        // V102: year plausible na hole date na — age
        // "(017) 1234-5678" er 1234-5678 year-range bhebe
        // muche phone ta pass kore dito.
        return preg_replace(
            '/\b(?:18|19|20|21)\d{2}-\d{1,2}-\d{1,2}\b'
            .'|\b(?:18|19|20|21)\d{2}-(?:18|19|20|21)\d{2}\b'
            .'|\b\d{1,2}\/\d{1,2}\/\d{2,4}\b'
            .'|\b(?:18|19|20|21)\d{2}\/\d{1,2}\/\d{1,2}\b'
            .'|\b\d{1,2}:\d{2}(?::\d{2})?\s*(?:am|pm)?\b/i',
            ' ',
            $text
        );
    }

    /**
     * Digit run joined only by separators (space, dash, dot,
     * bullet, middle dot, en-dash, star, pipe, slash, backslash,
     * comma, colon, underscore, brackets, apostrophe).
     */
    private static function phonePattern(): string
    {
        return '/\+?\d[\d\s\-_\/().,*|•·–—:#~;\\\\\'’]{6,}\d/u';
    }

    /**
     * V102: 9+ digit run phone, kintu price list na —
     * "Mango 120, 130, 140, 150" age phone bole reject hoto.
     * Comma diye sajano 3-digit group er list (dam/quantity)
     * pass; group 4+ digit, shuru te + ba 0, ba onno separator
     * diye split hole phone-i dhora hobe (01712 345 678,
     * +880 1712 345678, 017 123 456 78 sob badha).
     */
    private static function isPhoneRun(string $run): bool
    {
        if (strlen(preg_replace('/\D+/', '', $run)) < 9) {
            return false;
        }
        if (preg_match('/^\d{3}(?:\s*,\s*\d{3})+$/', trim($run))) {
            return false;
        }

        return true;
    }

    public static function contains(?string $text): bool
    {
        if ($text === null || trim($text) === '') {
            return false;
        }
        $clean = self::clean($text);
        if (preg_match('/[\w.+-]+\s*@\s*[\w-]+\s*\.\s*[\w.]+/', $clean)) {
            return true;
        }
        if (preg_match_all(self::phonePattern(), $clean, $matches)) {
            foreach ($matches[0] as $run) {
                if (self::isPhoneRun($run)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Short field: whole value hidden when contact-like. */
    public static function mask(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }

        return self::contains($value) ? 'Hidden' : $value;
    }

    /** Long text: hide only the phone/email part, keep the note. */
    public static function maskText(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return $value;
        }
        if (! self::contains($value)) {
            return $value;
        }
        $text = self::normalize($value);
        $text = preg_replace(
            '/[\w.+-]+\s*@\s*[\w-]+\s*\.\s*[\w.]+/',
            'Hidden',
            $text
        );

        return preg_replace_callback(
            self::phonePattern(),
            fn ($m) => self::isPhoneRun($m[0]) ? 'Hidden' : $m[0],
            $text
        );
    }
}

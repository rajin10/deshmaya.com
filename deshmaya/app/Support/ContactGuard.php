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
        // V138: HTML entity email ("john&#64;gmail.com",
        // "john&commat;gmail.com") bypass korto — age decode.
        $text = html_entity_decode($text,
            ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
        $map = ['＠' => '@', '．' => '.', '。' => '.', '＋' => '+',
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
        // V106: URL-encoded / underscore email form bypass korto
        // ("john%40gmail.com", "john_at_gmail_dot_com").
        // V138: double-encoded "%2540" o ek-i poth e asbe.
        $text = str_ireplace(['%2540', '%252e', '%40', '%2e'],
            ['@', '.', '@', '.'], $text);
        $text = preg_replace(
            '/([\w.+-]+)_at_([a-z][\w-]*)_dot_([a-z]{2,})/i',
            '$1@$2.$3', $text);
        $text = preg_replace(
            '/([\w.+-]+)_at_([a-z][\w-]*)\.([a-z]{2,})/i',
            '$1@$2.$3', $text);
        $text = preg_replace(
            '/([\w.+-]+)@([a-z][\w-]*)_dot_([a-z]{2,})/i',
            '$1@$2.$3', $text);
        // V108: "john-at-gmail-dot-com" hyphen form bypass korto.
        $text = preg_replace(
            '/([\w.+]+)-at-([a-z][\w-]*?)-dot-([a-z]{2,})/i',
            '$1@$2.$3', $text);
        // V137: "john-at-gmail.com" (-dot- chara) bypass korto.
        $text = preg_replace(
            '/([\w.+]+)-at-([a-z][\w-]*)\.([a-z]{2,})/i',
            '$1@$2.$3', $text);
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
        // {dot} o: "john{at}gmail{dot}com" age bypass korto
        // ([dot]/(dot) dhora porto, {dot} porto na).
        $text = preg_replace(
            '/([\w-]+)\s*(?:\[\s*dot\s*\]|\(\s*dot\s*\)|\{\s*dot\s*\})\s*([a-z]{2,})/i',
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
            .'|\b(?:18|19|20|21)\d{2}\.\d{1,2}\.\d{1,2}\b'
            // V106: range chara time pattern "01:71:23:45:67:8"
            // ke time bhebe muche phone pass kore dito. Hour
            // 0-23, minute/second 0-59 holei time.
            // Colon-chain er majher ongsho time na: age-pore
            // digit-colon thakle time hisebe muchbe na.
            .'|(?<!\d:)(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?(?!\:\d)\s*(?:am|pm)?\b/i',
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
        // V106: '+' / '=' separator phone bypass korto
        // ("01712+345+678", "01712=345678").
        // [] / {} separator o bypass korto ("01712[345]678").
        // V108: backtick/caret/ampersand separator bypass korto.
        // V123: emoji/symbol separator bypass korto
        // ("01712😀345678", "01712×345678", "01712−345678"
        // U+2212) — sob Unicode symbol (\p{S}: emoji, ×, −,
        // currency) ar punctuation (\p{P}: §¶†‡…) separator.
        // V127: combining mark, 880-anchor, 5-word phone o badha.
        return '/\+?\d[\d\s\-_\/().,*|•·–—:#~;+=\[\]{}<>`^&%$!?"\\\\\'’\p{S}\p{P}\p{M}]{6,}\d/u';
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
        // V106: boro price "1,250,000,000" / "12,500,000.50"
        // phone bole reject hoto — 1-3 digit prothom group +
        // decimal shoho comma price pass.
        if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', trim($run))
            || preg_match('/^\d{3}(?:\s*,\s*\d{3})+$/', trim($run))
            // V111: "1250, 1300, 1400" price list phone bole
            // reject hoto. 0/+ diye shuru hole phone-i thakbe.
            || preg_match('/^[1-9]\d{2,4}(?:\s*,\s*[1-9]\d{2,4})+$/', trim($run))) {
            return false;
        }
        // V123: × ekhon separator, tai "1200×800×600" carton
        // dimension 10 digit run hoye phone bole reject hoto.
        // Shuru 1-9, protita ongsho choto (≤5/≤4 digit, decimal
        // cholbe) hole dimension pass; shuru 0/+ hole phone-i
        // ("01712×345678" badha). "1200x800x600" letter-jora —
        // letterPhonePattern shuru 0/+ chara dhore na, pass.
        if (preg_match('/^[1-9]\d{0,4}(?:\.\d+)?(?:\s*[×✕]\s*\d{1,4}(?:\.\d+)?)+$/u', trim($run))) {
            return false;
        }

        return true;
    }

    /**
     * V120: email pattern ek jaygay — contains/mask sync.
     * "john@gmail,com" comma-domain form o badha; dam
     * "mango@1200,1300" na (domain/TLD letter lagbe).
     */
    private static function emailPattern(): string
    {
        // V137: homograph domain ("john@gmаil.com" Cyrillic а)
        // bypass korto — \w ASCII-only, tai domain e \p{L}.
        // "john@gmail_com" / "gmail-dot-com" / "gmail;com"
        // obfuscation o badha: letter domain + [-_;:,] + letter
        // TLD. "mango@1200-1300" dam pass (domain digit shuru).
        return '/[\w.+-]+\s*@\s*(?:(?:[\w-]|\p{L})+\s*\.\s*[\w.]+'
            .'|(?:[a-z]|\p{L})[\w\p{L}-]*\s*[,\\-_;:]\s*[a-z]{2,})/iu';
    }

    /**
     * V120: letter diye jora phone ("01712a345678") pass
     * kore jeto. Shuru 0 ba + holei, digit kompokkhe 9 —
     * "1200x800x600" dimension (shuru 1) ar "0.5kg" pass.
     */
    private static function letterPhonePattern(): string
    {
        // V137: non-ASCII letter separator ("01712ক345678",
        // Cyrillic letter) bypass korto — [a-zA-Z] sudhu chilo.
        // Shuru 0/+ ar 9+ digit guard ek-i, tai "1200x800x600"
        // dimension pass kore.
        // V138: multi-letter separator ("01712call345678")
        // bypass korto — letter-run allow, 9+ digit guard ek-i.
        return '/(?<![\w+])(?:\+0?\d*|0\d*|880\d*)'
            .'(?:\p{L}[\p{L}\p{M}]{0,11}\d+)+/u';
    }

    private static function isLetterPhone(string $run): bool
    {
        return strlen(preg_replace('/\D+/', '', $run)) >= 9;
    }

    /**
     * V125: word diye jora phone ("01712 call 345678",
     * "01712 x 345678") pass kore jeto. Shuru 0/+ , majhe
     * choto word (1-6 letter), mot digit 9-15 hole phone.
     * "500 kg, 2026 season" / price list shuru 0 na, pass.
     */
    private static function wordPhonePattern(): string
    {
        // V126: Bangla/long/multi word ("01712 কল 345678",
        // "01712 call me 345678") o dhora porbe.
        return '/(?<![\w+])(?:\+\d{1,3}|0\d{2,5}|880\d{2,5})'
            .'(?:\s+\p{L}[\p{L}\p{M}]{0,11}){1,5}\s+\d{2,7}'
            .'(?:[\s\-.]\d{2,7})*/u';
    }

    private static function isWordPhone(string $run): bool
    {
        $digits = strlen(preg_replace('/\D+/', '', $run));

        return $digits >= 9 && $digits <= 15;
    }

    public static function contains(?string $text): bool
    {
        if ($text === null || trim($text) === '') {
            return false;
        }
        $clean = self::clean($text);
        if (preg_match(self::emailPattern(), $clean)) {
            return true;
        }
        if (preg_match_all(self::phonePattern(), $clean, $matches)) {
            foreach ($matches[0] as $run) {
                if (self::isPhoneRun($run)) {
                    return true;
                }
            }
        }
        if (preg_match_all(self::letterPhonePattern(), $clean, $matches)) {
            foreach ($matches[0] as $run) {
                if (self::isLetterPhone($run)) {
                    return true;
                }
            }
        }
        if (preg_match_all(self::wordPhonePattern(), $clean, $matches)) {
            foreach ($matches[0] as $run) {
                if (self::isWordPhone($run)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Short field: whole value hidden when contact-like. */
    /**
     * V119: legacy status form value te raw thakle page source e
     * contact beriye jeto (display masked holeo). Known status
     * jemon ache; legacy hole HMAC token, server miliye ney.
     */
    public static function statusToken(?string $status, array $known): ?string
    {
        if ($status === null || $status === ''
            || in_array($status, $known, true)) {
            return $status;
        }

        return 'legacy:'.substr(hash_hmac('sha256', $status,
            (string) config('app.key')), 0, 32);
    }

    public static function statusMatches(?string $sent, ?string $status, array $known): bool
    {
        return $sent !== null && $sent !== ''
            && hash_equals((string) self::statusToken($status, $known), $sent);
    }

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
            self::emailPattern(),
            'Hidden',
            $text
        );
        // V120: letter-jora phone o mask (contains er motoi).
        $text = preg_replace_callback(
            self::letterPhonePattern(),
            fn ($m) => self::isLetterPhone($m[0]) ? 'Hidden' : $m[0],
            $text
        );
        $text = preg_replace_callback(
            self::wordPhonePattern(),
            fn ($m) => self::isWordPhone($m[0]) ? 'Hidden' : $m[0],
            $text
        );

        return preg_replace_callback(
            self::phonePattern(),
            fn ($m) => self::isPhoneRun($m[0]) ? 'Hidden' : $m[0],
            $text
        );
    }
}

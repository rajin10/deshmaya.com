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
    /** V160: public phone input — en-dash/minus/NBSP ar
     *  "extension 89"/"ext: 89" copy-paste holeo asol buyer
     *  atke jeto. Intake regex er age sajiye nao. */
    public static function phoneInput(string $text): string
    {
        $text = self::normalize($text);
        $text = str_replace(
            ["\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}",
                "\u{2014}", "\u{2212}", "\u{00A0}", "\u{2009}",
                "\u{202F}"],
            ['-', '-', '-', '-', '-', '-', ' ', ' ', ' '], $text);
        $text = preg_replace('/\bextension\s*:?\s*/i', 'ext ', $text) ?? $text;
        $text = preg_replace('/\bext\s*:\s*/i', 'ext ', $text) ?? $text;

        return trim($text);
    }

    /** Convert look-alike digits/marks to ASCII, drop zero-width. */
    public static function normalize(string $text): string
    {
        // V151: invalid UTF-8 thakle /u regex fail-open hoto —
        // ASCII ongsho rekhe baki byte bad dao, phone dhora porbe.
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = preg_replace('/[^\x00-\x7F]/', '', $text) ?? '';
        }
        // V138: HTML entity email ("john&#64;gmail.com",
        // "john&commat;gmail.com") bypass korto — age decode.
        // V152: double-encoded entity ("john&amp;#64;gmail.com")
        // ek decode e "john&#64;..." theke jeto — stable
        // na howa porjonto, max 3 bar.
        for ($i = 0; $i < 3; $i++) {
            $decoded = html_entity_decode($text,
                ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) {
                break;
            }
            $text = $decoded;
        }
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
        // V151: private-use/control separator ("01712\u{E000}345678")
        // diyeo split hoto — tab/newline chara sob \p{C} bad.
        $stripped = preg_replace('/(?![\t\n\r])\p{C}/u', '', $text);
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
            // V151: Tibetan/Mongolian/Sinhala/Adlam shoho baki
            // digit block — listed na thakle phone pass korto.
            0x0F20, 0x1810, 0x0DE6, 0x1E950, 0x104A0, 0x11066,
            0x110F0, 0x11136, 0x111D0, 0x116C0, 0x118E0, 0x11950,
            0x11C50, 0x11D50, 0x11DA0, 0x11F50, 0x16A60, 0x16AC0,
            0x16B50, 0x1D7E2, 0x1D7EC, 0x1D7F6] as $zero) {
            for ($i = 0; $i <= 9; $i++) {
                $map[mb_chr($zero + $i, 'UTF-8')] = (string) $i;
            }
        }
        $text = strtr($text, $map);
        // V106: URL-encoded / underscore email form bypass korto
        // ("john%40gmail.com", "john_at_gmail_dot_com").
        // V138: double-encoded "%2540" o ek-i poth e asbe.
        // V152: triple-encoded "%252540" o ek-i poth e asbe.
        $text = str_ireplace(
            ['%252540', '%25252e', '%2540', '%252e', '%40', '%2e'],
            ['@', '.', '@', '.', '@', '.'], $text);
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
        // V143: slash email ("john/at/gmail/dot/com",
        // "john/at/gmail.com", "john@gmail/dot/com") bypass
        // korto. Domain/TLD letter lagbe, tai dam/date pass.
        $text = preg_replace(
            '/([\w.+-]+)\s*\/\s*at\s*\/\s*([a-z][\w-]*)'
            .'\s*(?:\/\s*dot\s*\/|\.)\s*([a-z]{2,})/i',
            '$1@$2.$3', $text);
        $text = preg_replace(
            '/([\w.+-]+)\s*(?:@|\s+at\s+)([a-z][\w-]*)'
            .'\s*\/\s*dot\s*\/\s*([a-z]{2,})/i',
            '$1@$2.$3', $text);
        // V152: symbol-ghora at ("john|at|gmail.com",
        // ":at:", ";at;", "~at~", "#at#", "=at=") bypass korto.
        $text = preg_replace(
            '/([\w.+-]+)\s*[|:;~#=]\s*at\s*[|:;~#=]\s*/i',
            '$1@', $text);
        // V152: "john at example,com" comma-domain word form.
        $text = preg_replace(
            '/([\w.+-]+)\s+at\s+([a-z][\w-]*),([a-z]{2,})/i',
            '$1@$2.$3', $text);
        // V152: spaced-letter email ("j o h n @ e x a m p l e
        // . c o m") bypass korto, spaced-digit phone dhora
        // porto. Local/domain/tld protteke 2+ ek-letter.
        $text = preg_replace_callback(
            '/(?<![\p{L}])(?:\p{L} ){2,}\p{L}\s*@\s*'
            .'(?:\p{L} ){2,}\p{L}\s*\.\s*(?:\p{L} ){1,}\p{L}'
            .'(?![\p{L}])/u',
            fn ($m) => str_replace(' ', '', $m[0]), $text);
        // "john[at]gmail.com" / "john at gmail dot com" -> email.
        // Word form only with a real domain after it, so
        // "meet at 10 dot 30" / "price at Dhaka" stay normal text.
        // V151: <at>/<dot> ar [.]/(.)/{.} form o bypass korto.
        $text = preg_replace(
            '/([\w.+-]+)\s*(?:\[\s*at\s*\]|\(\s*at\s*\)|\{\s*at\s*\}|<\s*at\s*>)\s*/i',
            '$1@',
            $text
        );
        $text = preg_replace(
            '/([\w-]+)\s*(?:\[\s*\.\s*\]|\(\s*\.\s*\)|\{\s*\.\s*\}|<\s*\.\s*>)\s*([a-z]{2,})/i',
            '$1.$2',
            $text
        );
        // V151: "john@[gmail].com" bracket-domain bypass korto.
        $text = preg_replace(
            '/@\s*(?:\[\s*([a-z][\w-]*)\s*\]|\(\s*([a-z][\w-]*)\s*\)|\{\s*([a-z][\w-]*)\s*\}|<\s*([a-z][\w-]*)\s*>)\s*\./i',
            '@$1$2$3$4.',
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
            '/([\w-]+)\s*(?:\[\s*dot\s*\]|\(\s*dot\s*\)|\{\s*dot\s*\}|<\s*dot\s*>)\s*([a-z]{2,})/i',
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
        $digits = preg_replace('/\D+/', '', $run);
        if (strlen($digits) < 9) {
            return false;
        }
        // V151: price/dimension exemption BD mobile keo chere
        // dito ("8,801,712,345,678", "1712, 345, 678",
        // "88017×1234×5678") — separator bad dile hubhu BD
        // mobile hole exemption er agei phone.
        if (preg_match('/^(?:8801[3-9]\d{8}|01[3-9]\d{8}|1[3-9]\d{8})$/',
            $digits)) {
            return true;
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
        // V148: "john@@gmail.com" ar atext local part
        // ("john!@gmail.com", "john#tag@…") bypass korto —
        // local part e RFC atext char, @ ekadhik cholbe.
        // Domain/TLD letter guard ek-i, tai dam pass kore.
        // V150: slash/pipe/tilde/hash separator
        // ("john@gmail/com", "john@gmail|com") ar space
        // separator ("john@gmail com") bypass korto. Space
        // form e known TLD lagbe, tai "meet@Dhaka city"
        // normal text pass kore. Non-ASCII local part
        // ("josé@gmail.com", Cyrillic homograph, variation
        // selector shoho) o badha — local e \p{L}\p{M}\p{N}.
        // V151: baki symbol separator (gmail=com, gmail*com,
        // gmail•com, gmail—com), bracket TLD (gmail[com]),
        // quoted local ("john smith"@…), IP literal
        // (john@[192.168.1.1]) ar space-split domain
        // (john@g mail.com) bypass korto. Sentence punctuation
        // (! ? ' ") separator na — "meet@Dhaka! Tomorrow"
        // normal text thakbe.
        // V152: bracket-ghora local ("(john)@gmail.com") ar
        // domain er age dot ("john@.gmail.com") bypass korto.
        // "(mango)@1200,1300" dam pass — domain letter lagbe.
        return '/(?:"[^"\r\n]+"'
            // URL query prefix ("/products?email=a@x.com")
            // local part e dhuke puro path mask korto —
            // / ? = local part theke bad, asol email
            // substring hishebei dhora porbe.
            .'|[\[({<]?[\w.+\-!#$%&\'*^`{|}~\p{L}\p{M}\p{N}]+'
            .'[\])}>]?)\s*@+\s*'
            .'(?:\[\d{1,3}(?:\.\d{1,3}){3}\]'
            .'|\.?\s*(?:[\w-]|\p{L})+\s*\.\s*[\w.]+'
            .'|(?:[a-z]|\p{L})[\w\p{L}-]*\s*'
            .'[,\\-_;:\/|~#=+&%*^$•·—–]\s*[a-z]{2,}'
            .'|(?:[a-z]|\p{L})[\w\p{L}-]*\s*[\[({<]\s*[a-z]{2,}\s*[\])}>]'
            .'|(?:[a-z]|\p{L})[\w\p{L}-]*\s+[a-z]{2,}\s*\.\s*'
            .'(?:com|info|net|org|biz|bd|io|co|me|uk|us)\b'
            .'|(?:[a-z]|\p{L})[\w\p{L}-]*\s+'
            .'(?:com|info|net|org|biz|bd|io|co|me|uk|us)\b)/iu';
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
        // V143: 12-char cap chilo, tai lomba letter-run
        // ("01712verylongwordddd345678") bypass korto — cap
        // bad, 9+ digit + shuru 0/+/880 guard ek-i thake.
        // V151: trunk-0 chara BD mobile ("1712a345678") o
        // bypass korto — 1[3-9] anchor, dimension
        // "1200x800x600" (12 diye suru) ekhono pass.
        // "1,250,000" dam er sesher "000" theke phone
        // shuru hoto — digit+separator er thik pore
        // phone shuru hobe na.
        return '/(?<![\w+])(?<!\d[\s\-.,\/:;])(?:\+0?\d*|0\d*|880\d*|1[3-9]\d{2})'
            .'(?:\p{L}[\p{L}\p{M}]*\d+)+/u';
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
        // V143: seam form ("01712call 345678",
        // "01712 call345678") ar 12-char er beshi lomba word
        // bypass korto — word er age/pore space optional, cap
        // bad. Shuru 0/+/880 ar 9-15 digit guard ek-i, tai
        // "1200x800x600" / "500 kg, 2026 season" pass kore.
        // V150: 5-word cap ar ekta word-run diye lomba bakko
        // ("01712 please call me right now today 345678")
        // ar bar-bar word+digit ("01712 call 345 call 678")
        // bypass korto — cap bad, segment repeat hobe.
        // Possessive quantifier: lomba bakko te word bhag
        // kore backtrack explosion hobe na, match ek-i.
        // V151: punctuation/emoji diye ghora word
        // ("01712 boxes, call 345678", "01712-call-345678",
        // "01712 (call) 345678"), spaced country code
        // ("+880 1712 call 345678"), bracket trunk
        // ("(01712) call 345678"), trunk-0 chara mobile
        // ("1712 call 345678") ar sesher digit group e
        // comma/slash/colon ("345,678") bypass korto.
        // Digit+separator er pore phone shuru na —
        // "1,250,000 taka ... 2026" dam/date false phone
        // hoto (letterPhonePattern er ek-i guard).
        return '/(?<![\w+])(?<!\d[\s\-.,\/:;])(?:\+\d{1,3}[\s\-.]?\d{2,6}'
            .'|\(\d{3,6}\)|0\d{2,5}|880[\s\-.]?\d{2,6}'
            .'|1[3-9]\d{2}'
            .'|\+\d{1,3})'
            .'(?:[\s\p{P}\p{S}]*+\p{L}[\p{L}\p{M}]*+)+'
            .'[\s\p{P}\p{S}]*\d{2,7}'
            .'(?:(?:[\s\p{P}\p{S}]*+\p{L}[\p{L}\p{M}]*+)+'
            .'[\s\p{P}\p{S}]*\d{2,7}'
            .'|[\s\-.,\/:;]\d{2,7})*/u';
    }

    private static function isWordPhone(string $run): bool
    {
        // V151: 15-digit cap decoy chunk diye par hoto
        // ("01712 call 345678 call 12345" = 16 digit, prothom
        // 11 digit-i puro phone) — letter-phone er moto cap nai.
        return strlen(preg_replace('/\D+/', '', $run)) >= 9;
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
        // V151: digit word e lekha phone ("01712 three four
        // five six seven eight", puro spelled number) pass
        // korto. 3+ digit-word thakle digit e bodle abar
        // phone pattern chalao; "one two three" / "pack one
        // box" phone hobe na.
        $spelled = self::spelledDigitText($clean);
        if ($spelled !== null) {
            if (preg_match_all(self::phonePattern(), $spelled, $matches)) {
                foreach ($matches[0] as $run) {
                    if (self::isPhoneRun($run)) {
                        return true;
                    }
                }
            }
            if (preg_match_all(self::wordPhonePattern(), $spelled, $matches)) {
                foreach ($matches[0] as $run) {
                    if (self::isWordPhone($run)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * V153: lomba field er bhitore lukano fragment (digit run,
     * spelled sequence, @-wala token) — cross-record check
     * 80-char cap e puro field skip kore dito.
     *
     * @return array<int, string>
     */
    public static function fragments(?string $text): array
    {
        $text = trim((string) $text);
        if ($text === '') {
            return [];
        }
        $out = [];
        if (preg_match_all(
            '/\p{Nd}(?:[\s\-().\/]*\p{Nd}){3,}/u', $text, $m)) {
            foreach ($m[0] as $run) {
                $out[] = trim($run);
            }
        }
        $map = self::spelledDigitMap();
        if (preg_match_all(
            '/(?<![\p{L}])(?:'.implode('|', array_keys($map)).')'
            .'(?:[\s\-]+(?:'.implode('|', array_keys($map)).')){2,}'
            .'(?![\p{L}])/iu', $text, $m)) {
            foreach ($m[0] as $run) {
                $out[] = trim($run);
            }
        }
        // V154: lomba field er domain half ("... gmail.com
        // ...") fragment hoto na, tai onno record er
        // "john@" half cross check e dhora porto na.
        // Bounded: label/TLD length cap, max 20 domain.
        if (preg_match_all(
            '/(?<![\p{L}\p{N}@.\-])[\p{L}][\p{L}\p{N}\-]{0,62}'
            .'(?:\.[\p{L}][\p{L}\p{N}\-]{0,62})*\.[a-z]{2,24}'
            .'(?![\p{L}\p{N}\-])/iu', $text, $m)) {
            foreach (array_slice($m[0], 0, 20) as $domain) {
                if (mb_strlen($domain) <= 80) {
                    $out[] = $domain;
                }
            }
        }
        $symbolTokens = 0;
        foreach (preg_split('/\s+/u', $text) ?: [] as $token) {
            if (str_contains($token, '@')
                || preg_match('/^(?:at|dot)$/iu', $token) === 1) {
                $out[] = $token;
                continue;
            }
            // V154: symbol-ghora at/dot token ("john|at|",
            // "(at)", "gmail|dot|com") o fragment na hole
            // cross-record guard half ta dekhtei peto na.
            // Token length + count bounded, sadharon lekha na.
            if ($symbolTokens < 20 && mb_strlen($token) <= 80
                && preg_match(
                    '/[|:;~#=\[\](){}<>](?:at|dot)'
                    .'[|:;~#=\[\](){}<>]/iu', $token) === 1) {
                $out[] = $token;
                $symbolTokens++;
            }
        }

        return array_values(array_unique($out));
    }

    /** V153: spelled digit-word count — fragment prefilter e. */
    public static function spelledDigitCount(?string $text): int
    {
        if ($text === null || trim($text) === '') {
            return 0;
        }
        $map = self::spelledDigitMap();

        return (int) preg_match_all(
            '/(?<![\p{L}])(?:'.implode('|', array_keys($map)).')(?![\p{L}])/iu',
            self::clean($text));
    }

    /** V153: literal + spelled digit mot — cross-record prefilter. */
    public static function digitCount(?string $text): int
    {
        if ($text === null) {
            return 0;
        }

        return (int) preg_match_all('/\p{Nd}/u', $text)
            + self::spelledDigitCount($text);
    }

    private static function spelledDigitMap(): array
    {
        return ['zero' => '0', 'one' => '1', 'two' => '2',
            'three' => '3', 'four' => '4', 'five' => '5',
            'six' => '6', 'seven' => '7', 'eight' => '8',
            'nine' => '9', 'shunno' => '0', 'ek' => '1',
            'dui' => '2', 'tin' => '3', 'char' => '4',
            'pach' => '5', 'panch' => '5', 'choy' => '6',
            'chhoy' => '6', 'sat' => '7', 'aat' => '8',
            'noy' => '9', 'shat' => '7', 'aath' => '8',
            'noi' => '9', 'chhoi' => '6', 'শূন্য' => '0', 'এক' => '1',
            'দুই' => '2', 'তিন' => '3', 'চার' => '4',
            'পাঁচ' => '5', 'ছয়' => '6', 'সাত' => '7',
            'আট' => '8', 'নয়' => '9'];
    }

    /** Digit-word gula digit e bodlano text, 3+ word na hole null. */
    private static function spelledDigitText(string $clean): ?string
    {
        $map = self::spelledDigitMap();
        $count = 0;
        $text = preg_replace_callback(
            '/(?<![\p{L}])(?:'.implode('|', array_keys($map)).')(?![\p{L}])/iu',
            function ($m) use ($map, &$count) {
                $count++;

                return $map[mb_strtolower($m[0])] ?? $m[0];
            },
            $clean);

        return $count >= 3 && is_string($text) ? $text : null;
    }

    /** Short field: whole value hidden when contact-like. */
    /**
     * V119: legacy status form value te raw thakle page source e
     * contact beriye jeto (display masked holeo). Known status
     * jemon ache; legacy hole HMAC token, server miliye ney.
     */
    public static function statusToken(?string $status, array $known): ?string
    {
        if ($status === null || $status === '') {
            return $status;
        }
        // V145: whitespace-only legacy status token hoye UI
        // dead-end banto (server '' dhore, blade legacy dhore).
        if (TextGuard::invisibleOnly($status)) {
            return '';
        }
        // V144: legacy casing/space (' Held ', 'Available')
        // known status-i — token na, canonical tai ferot.
        // V188: 'in transit'/'out-of-stock' separator variant-o
        // known status-i, duplicate legacy option hobe na.
        // V190: NBSP variant-o ("in\u{00A0}transit").
        $normalized = TextGuard::statusKey($status);
        if (in_array($normalized, $known, true)) {
            return $normalized;
        }
        if (in_array($status, $known, true)) {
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

    /**
     * V147: field gulay bhag kora contact kina — full join,
     * reverse join, ar jekono pair (dui order ei). Write-side
     * guard sob jaygay ek-i hisab (BD te pair check chilo na).
     */
    public static function splitContains(array $texts): bool
    {
        $parts = array_values(array_filter($texts,
            fn ($t) => $t !== null && trim((string) $t) !== ''));
        $parts = array_values(array_filter($parts,
            fn ($t) => ! self::contains((string) $t)));
        if (count($parts) < 2) {
            return false;
        }
        $joined = fn (array $list) => self::contains(implode('', $list))
            || self::contains(implode(' ', $list));
        if ($joined($parts) || $joined(array_reverse($parts))) {
            return true;
        }
        foreach ($parts as $i => $first) {
            foreach (array_slice($parts, $i + 1) as $second) {
                if ($joined([$first, $second])
                    || $joined([$second, $first])) {
                    return true;
                }
            }
        }
        // V148: tin field e bhag kora email (john / com /
        // @gmail.) full/reverse/pair e mile na, kintu jekono
        // order e sajalei email — ordered triple o check.
        // V151: char field e bhag (john / @ / gmail / .com
        // ulta-palta order e) triple eo mile na — quadruple
        // pass o lagbe.
        // V152: panch field e bhag (john / com / @ / . /
        // gmail) quad eo mile na — five pass o lagbe.
        return self::splitTripleKeys($parts) !== []
            || self::splitQuadKeys($parts) !== []
            || self::splitFiveKeys($parts) !== [];
    }

    /**
     * V152: panch-ta fragment jekono order e jora dile
     * contact hoy emon five gulor key. Candidate choto
     * fragment, rank cap 6 (720 permutation, bounded),
     * @/at/dot wala fragment kompokkhe ekta lagbei —
     * na hole email hote pare na, phone 5-way split
     * pair/triple/full join ei dhora pore.
     */
    private static function splitFiveKeys(array $parts): array
    {
        $parts = array_filter($parts, fn ($t) =>
            mb_strlen(trim((string) $t)) <= 30
            && (preg_match('/\d|@/', (string) $t) === 1
                || preg_match('/\b(?:at|dot)\b/i',
                    (string) $t) === 1
                || preg_match('/^\S{1,30}$/u',
                    trim((string) $t)) === 1));
        if (count($parts) < 5) {
            return [];
        }
        if (count($parts) > 6) {
            $rank = [];
            foreach ($parts as $key => $part) {
                $rank[$key] = self::fragmentRank((string) $part);
            }
            $ranked = array_keys($parts);
            usort($ranked, fn ($a, $b) => $rank[$b] <=> $rank[$a]);
            $keep = array_slice($ranked, 0, 6);
            $parts = array_filter($parts,
                fn ($key) => in_array($key, $keep, true),
                ARRAY_FILTER_USE_KEY);
        }
        $keys = array_keys($parts);
        $hasAt = [];
        foreach ($parts as $key => $part) {
            $hasAt[$key] = str_contains((string) $part, '@')
                || preg_match('/\b(?:at|dot)\b/i',
                    (string) $part) === 1;
        }
        if (! in_array(true, $hasAt, true)) {
            return [];
        }
        $hit = [];
        foreach ($keys as $a) {
            foreach ($keys as $b) {
                if ($b === $a) continue;
                foreach ($keys as $c) {
                    if ($c === $a || $c === $b) continue;
                    foreach ($keys as $d) {
                        if ($d === $a || $d === $b || $d === $c) continue;
                        foreach ($keys as $e) {
                            if ($e === $a || $e === $b || $e === $c
                                || $e === $d) continue;
                            $five = [$a, $b, $c, $d, $e];
                            $anyAt = false;
                            foreach ($five as $key) {
                                $anyAt = $anyAt || $hasAt[$key];
                            }
                            if (! $anyAt) continue;
                            $list = array_map(
                                fn ($key) => (string) $parts[$key],
                                $five);
                            if (self::contains(implode('', $list))
                                || self::contains(
                                    implode(' ', $list))) {
                                foreach ($five as $key) {
                                    $hit[$key] = true;
                                }
                            }
                        }
                    }
                }
            }
        }

        return array_keys($hit);
    }

    /**
     * V151: char-ta fragment jekono order e jora dile contact
     * hoy emon quadruple gulor key. Candidate choto fragment
     * (≤30 char, ek-token ba digit/@/at/dot), rank diye cap 8
     * — permutation khoroch bounded. @/at/dot na thakle
     * kompokkhe 3-ta digit-wala fragment + mot 9+ digit lagbe.
     */
    private static function splitQuadKeys(array $parts): array
    {
        $parts = array_filter($parts, fn ($t) =>
            mb_strlen(trim((string) $t)) <= 30
            && (preg_match('/\d|@/', (string) $t) === 1
                || preg_match('/\b(?:at|dot)\b/i',
                    (string) $t) === 1
                || preg_match('/^\S{1,30}$/u',
                    trim((string) $t)) === 1));
        if (count($parts) < 4) {
            return [];
        }
        if (count($parts) > 8) {
            $rank = [];
            foreach ($parts as $key => $part) {
                $rank[$key] = self::fragmentRank((string) $part);
            }
            $ranked = array_keys($parts);
            usort($ranked, fn ($a, $b) => $rank[$b] <=> $rank[$a]);
            $keep = array_slice($ranked, 0, 8);
            $parts = array_filter($parts,
                fn ($key) => in_array($key, $keep, true),
                ARRAY_FILTER_USE_KEY);
        }
        $keys = array_keys($parts);
        $meta = [];
        foreach ($parts as $key => $part) {
            $meta[$key] = [
                str_contains((string) $part, '@')
                    || preg_match('/\b(?:at|dot)\b/i',
                        (string) $part) === 1,
                strlen(preg_replace('/\D+/', '', (string) $part)),
            ];
        }
        $hit = [];
        foreach ($keys as $a) {
            foreach ($keys as $b) {
                if ($b === $a) {
                    continue;
                }
                foreach ($keys as $c) {
                    if ($c === $a || $c === $b) {
                        continue;
                    }
                    foreach ($keys as $d) {
                        if ($d === $a || $d === $b || $d === $c) {
                            continue;
                        }
                        $quad = [$a, $b, $c, $d];
                        $hasAt = false;
                        $digits = 0;
                        $digitParts = 0;
                        foreach ($quad as $key) {
                            $hasAt = $hasAt || $meta[$key][0];
                            $digits += $meta[$key][1];
                            $digitParts += $meta[$key][1] > 0 ? 1 : 0;
                        }
                        if (! $hasAt
                            && ($digits < 9 || $digitParts < 3)) {
                            continue;
                        }
                        $list = array_map(
                            fn ($key) => (string) $parts[$key], $quad);
                        if (self::contains(implode('', $list))
                            || self::contains(implode(' ', $list))) {
                            foreach ($quad as $key) {
                                $hit[$key] = true;
                            }
                        }
                    }
                }
            }
        }

        return array_keys($hit);
    }

    /**
     * V151: fragment rank — @-shape (shuru/sesh @, @. ba .@)
     * ar digit-only fragment age; majhkhane @ wala filler
     * ("x@yz1") age ashle asol fragment cap er baire jeto.
     */
    private static function fragmentRank(string $part): int
    {
        $trimmed = trim($part);

        return (preg_match('/(?:^@|@$|@\.|\.@)/', $trimmed) === 1
                || preg_match('/\b(?:at|dot)\b/i', $trimmed) === 1
                ? 100 : 0)
            + (preg_match('/^\+?[\d\s\-().]+$/', $trimmed) === 1
                ? 40 : 0)
            + strlen(preg_replace('/\D+/', '', $part))
            + (preg_match('/^\S{1,30}$/u', $trimmed) === 1 ? 2 : 0)
            - min(mb_strlen($trimmed), 20);
    }

    /**
     * V148: tin-ta fragment jekono order e jora dile contact
     * hoy emon triple gulor key. Part beshi hole fragment
     * prefilter + cap 12 — permutation khoroch bounded
     * thakbe, filler diye check bondho hobe na. Prefilter:
     * triple e @ / at / dot word na thakle mot digit 9+ lagbe
     * (phone fragment), na hole email/phone hotei pare na.
     */
    private static function splitTripleKeys(array $parts): array
    {
        // Fragment choto hoy — lomba note ("meet at …") triple
        // candidate na, na hole prottek row te shoto join
        // check kore page slow hoto. Pair/full check ek-i.
        $parts = array_filter($parts,
            fn ($t) => mb_strlen(trim((string) $t)) <= 80);
        if (count($parts) > 12) {
            // V150: filler line beshi hole triple check-i bad
            // porto, 3-way split phone (01712 / 345 / 678 +
            // filler) beche jeto. Fragment-like part
            // (digit/@/at/dot, V149 filter er moto) ar choto
            // ek-token part (email er john/com fragment)
            // rekhe filler bad dao, tarpor cap.
            $parts = array_filter($parts, fn ($t) =>
                preg_match('/\d|@/', (string) $t) === 1
                || preg_match('/\b(?:at|dot)\b/i',
                    (string) $t) === 1
                || preg_match('/^\S{1,30}$/u',
                    trim((string) $t)) === 1);
        }
        if (count($parts) > 12) {
            // Tao beshi hole @/at/dot wala, beshi digit wala
            // ar ek-token fragment age rakho — khoroch
            // bounded thakbe, filler diye check bondho na.
            $rank = [];
            foreach ($parts as $key => $part) {
                // V151: fragmentRank — majhkhane @ wala filler
                // asol digit fragment ke cap er baire pathato.
                $rank[$key] = self::fragmentRank((string) $part);
            }
            $ranked = array_keys($parts);
            usort($ranked, fn ($a, $b) => $rank[$b] <=> $rank[$a]);
            $keep = array_slice($ranked, 0, 12);
            $parts = array_filter($parts,
                fn ($key) => in_array($key, $keep, true),
                ARRAY_FILTER_USE_KEY);
        }
        $keys = array_keys($parts);
        if (count($keys) < 3) {
            return [];
        }
        $meta = [];
        foreach ($parts as $key => $part) {
            $meta[$key] = [
                str_contains((string) $part, '@')
                    || preg_match('/\b(?:at|dot)\b/i',
                        (string) $part) === 1,
                strlen(preg_replace('/\D+/', '', (string) $part)),
            ];
        }
        $hit = [];
        foreach ($keys as $a) {
            foreach ($keys as $b) {
                if ($b === $a) {
                    continue;
                }
                foreach ($keys as $c) {
                    if ($c === $a || $c === $b) {
                        continue;
                    }
                    if (! $meta[$a][0] && ! $meta[$b][0]
                        && ! $meta[$c][0]
                        && $meta[$a][1] + $meta[$b][1]
                            + $meta[$c][1] < 9) {
                        continue;
                    }
                    $list = [(string) $parts[$a],
                        (string) $parts[$b], (string) $parts[$c]];
                    if (self::contains(implode('', $list))
                        || self::contains(implode(' ', $list))) {
                        $hit[$a] = $hit[$b] = $hit[$c] = true;
                    }
                }
            }
        }

        return array_keys($hit);
    }

    public static function mask(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        // V148: whitespace-only value jemon ache ferot dile
        // caller er ?: placeholder ('—' / 'Hidden') kaj korto
        // na, faka jayga dekhato. Faka string-i ferot dao —
        // concatenation/cast caller der jonno nirapod.
        // V188: NBSP/ZWSP-only value-o faka-i (trim e dhora
        // porto na, placeholder asto na).
        if (trim($value) === ''
            || TextGuard::invisibleOnly($value)) {
            return '';
        }

        return self::contains($value) ? 'Hidden' : $value;
    }

    /** Long text: hide only the phone/email part, keep the note. */
    public static function maskText(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        // V148: mask() er motoi whitespace-only faka hobe.
        // V188: NBSP/ZWSP-only-o faka.
        if (trim($value) === ''
            || TextGuard::invisibleOnly($value)) {
            return '';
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

        $masked = preg_replace_callback(
            self::phonePattern(),
            fn ($m) => self::isPhoneRun($m[0]) ? 'Hidden' : $m[0],
            $text
        );

        // V140: date/time diye bhag kora email
        // ("john@ 2026-01-01 gmail.com") contains() dhore
        // (clean date muche dey), kintu uporer mask pattern
        // original text e mile na — raw beriye jeto. Mask er
        // poreo contact thakle puro tai Hidden (fail-closed).
        return is_string($masked) && self::contains($masked)
            ? 'Hidden' : $masked;
    }

    /**
     * V140: legacy row er field gulay bhag kora contact —
     * prottek field alada mask pass kore, kintu page e
     * eksathe dekhale phone/email jora lege jay. $raw ar
     * $masked ek-i key te dao (masked = field onujayi
     * mask()/maskText() kora value). Sudhu jora laglei
     * contact hoy emon row te digit-wala ar porer field
     * gula Hidden hobe, jate second half na dekha jay.
     * V144: ekta field nijei contact-like hole (caller
     * mask koreche) seta bad diye baki fragment gula
     * jora check hobe — na hole 3-way split (0171 + 234
     * + 5678) onno field e full phone thaklei beche jeto.
     */
    public static function maskSplitRow(array $raw, array $masked): array
    {
        $parts = array_filter($raw,
            fn ($t) => $t !== null && trim((string) $t) !== '');
        // V144: nijei contact-like part bad — baki gula
        // eksathe contact hole segulo fragment, Hidden.
        $parts = array_filter($parts,
            fn ($t) => ! self::contains((string) $t));
        if (count($parts) < 2) {
            return $masked;
        }
        // Ulta order eo check: second half age, first half
        // pore thakleo page e duitai dekha jay.
        $reversed = array_reverse($parts);
        if (! self::contains(implode('', $parts))
            && ! self::contains(implode(' ', $parts))
            && ! self::contains(implode('', $reversed))
            && ! self::contains(implode(' ', $reversed))) {
            // V147: majhkhane onno field thakle full join e
            // contact mile na, kintu jekono dui field jora
            // dilei phone/email hoy (reverse order shoho) —
            // pair dhore duitai Hidden.
            $keys = array_keys($parts);
            foreach ($keys as $i => $firstKey) {
                foreach (array_slice($keys, $i + 1) as $secondKey) {
                    foreach ([[$firstKey, $secondKey],
                        [$secondKey, $firstKey]] as $pair) {
                        if (self::contains((string) $parts[$pair[0]]
                                .(string) $parts[$pair[1]])
                            || self::contains((string) $parts[$pair[0]]
                                .' '.(string) $parts[$pair[1]])) {
                            foreach ($pair as $key) {
                                if (array_key_exists($key, $masked)) {
                                    $masked[$key] = 'Hidden';
                                }
                            }
                        }
                    }
                }
            }
            // V148: tin field er permutation (john / com /
            // @gmail.) pair e dhora pore na — triple er
            // prottek fragment-i Hidden.
            foreach (self::splitTripleKeys($parts) as $key) {
                if (array_key_exists($key, $masked)) {
                    $masked[$key] = 'Hidden';
                }
            }
            // V151: char field er permutation (john / @ /
            // gmail / .com) triple eo dhora pore na.
            foreach (self::splitQuadKeys($parts) as $key) {
                if (array_key_exists($key, $masked)) {
                    $masked[$key] = 'Hidden';
                }
            }
            // V152: panch fragment er permutation o Hidden.
            foreach (self::splitFiveKeys($parts) as $key) {
                if (array_key_exists($key, $masked)) {
                    $masked[$key] = 'Hidden';
                }
            }

            return $masked;
        }
        $first = true;
        foreach ($parts as $key => $part) {
            // Prothom field digit chara hole thakte pare
            // (jemon "London"); digit thakle setao contact
            // er ongsho hote pare, tai Hidden.
            // V151: @/at/dot wala prothom field o contact er
            // ongsho ("john.smith@company" + ".com" e prothom
            // tai raw beriye jeto, sudhu TLD Hidden hoto).
            if ((! $first || preg_match('/\d|@|\b(?:at|dot)\b/i',
                    self::normalize((string) $part)))
                && array_key_exists($key, $masked)) {
                $masked[$key] = 'Hidden';
            }
            $first = false;
        }

        return $masked;
    }
}

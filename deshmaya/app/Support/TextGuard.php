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
        // V151: combining-mark-only ("\u{0301}") blank-looking
        // note save hoto — \p{M} o strip, asol lekha te letter
        // thakay visible thakbei.
        $visible = preg_replace(
            '/[\s\p{Z}\p{Cf}\p{M}]+/u', '', $value);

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

    /**
     * V153: Laravel integer rule JSON true/1.0 ke 1 dhore —
     * ID/target field e bool/float pass kore user/product 1
     * boshe jeto. Sudhu int ba digit-string cholbe.
     */
    public static function integerValue(): \Closure
    {
        return function ($attribute, $value, $fail) {
            if ($value === null || $value === '') {
                return;
            }
            if (! is_int($value)
                && ! (is_string($value)
                    && preg_match('/^[+-]?\d+$/', trim($value)) === 1)) {
                $fail('Write a whole number.');
            }
        };
    }

    /**
     * V153: single-line field e CRLF/control char dhukle
     * mail subject/UI te malformed lekha jeto.
     */
    public static function singleLine(): \Closure
    {
        return function ($attribute, $value, $fail) {
            if (is_string($value)
                && preg_match('/[\x00-\x08\x0A-\x1F\x7F\x{0085}\x{2028}\x{2029}]/u', $value) === 1) {
                $fail('Write it in one line.');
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
     * Trim validated strings the way TrimStrings used to, for
     * endpoints exempted from that middleware so visible() can
     * reject invisible-only optional text first. Empty-after-trim
     * becomes null, matching ConvertEmptyStringsToNull.
     */
    public static function trimValidated(array $validated): array
    {
        foreach ($validated as $key => $value) {
            if (is_string($value)) {
                $trimmed = preg_replace(
                    '/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u', '', $value);
                $validated[$key] = $trimmed === '' ? null : $trimmed;
            }
        }

        return $validated;
    }

    /**
     * Compare key: Cf bad, sob Unicode space ek space,
     * choto hater. "United\u{00A0}Kingdom" ar
     * "united  kingdom" ek key.
     */
    public static function normKey(?string $value): string
    {
        $text = (string) $value;
        // V150: fullwidth/circled/entity lekha ("Ｐｒｉｃｅ
        // ５００") alada key baniye duplicate save hoto,
        // duplicate naam er #id o milto na. ContactGuard
        // normalize diye age look-alike fold — space ar
        // punctuation thake, sudhu ek-i lekhar onno form
        // mile. Invalid UTF-8 hole ager pothei jabe.
        if (mb_check_encoding($text, 'UTF-8')) {
            $text = ContactGuard::normalize($text);
        }
        $text = preg_replace('/\p{Cf}/u', '', $text) ?? $text;
        $text = preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? $text;

        return mb_strtolower(trim($text));
    }

    /** V190: NBSP/ZWSP shoho Unicode space trim. */
    public static function unicodeTrim(?string $value): string
    {
        return preg_replace('/^[\s\p{Z}\p{Cf}]+|[\s\p{Z}\p{Cf}]+$/u',
            '', (string) $value) ?? trim((string) $value);
    }

    /**
     * V190: status/type key — 'in transit', 'in-transit',
     * "in\u{00A0}transit" sob 'in_transit'. Age prottek
     * jaygay ASCII-only copy chilo, NBSP variant unknown
     * hoye lock/count/filter hariye jeto.
     */
    public static function statusKey(?string $value): string
    {
        // V194: legacy 'closed.' / 'delivered.' punctuation
        // shoho unknown hoye lock bypass korto.
        // V218: bracket/quote shoho legacy status
        // ('(held)', '"closed"') unknown hoye hold/closed
        // lock faki dito. SQL chain e bracket fold depth
        // overflow (aggregate query) — lock path PHP tei,
        // SQL count e bracket status ekhono alada.
        return str_replace([' ', '-'], '_',
            str_replace(['.', ',', ';', ':', '!', '?',
                '(', ')', '[', ']', '{', '}', '"', "'",
                "\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"], '',
                self::normKey($value)));
    }

    /**
     * V192: naam/product duplicate key — "Fresh Foods Ltd."
     * ar "Fresh Foods Ltd", "Green-Chilli" ar "Green
     * Chilli" alada key baniye duplicate save hoto.
     * Sudhu naam/product match e; normKey onno jaygay
     * (price/note lekha) ager motoi thakbe.
     */
    public static function nameKey(?string $value): string
    {
        // V194: comma/semicolon variant o ek-i naam
        // ("Dhaka, Bangladesh" origin duplicate banto).
        // V205: 'Mango!'/'(Mango)' twin o ek-i naam —
        // label #id milto na, duplicate guard faki dito.
        // V217: CSV quote shoho naam ('"Fresh Foods"',
        // curly quote) o ek-i naam — duplicate partner.
        $key = preg_replace("/[-_.\/',;:!?()\u{2018}\u{2019}`\"\u{201C}\u{201D}]+/u",
            ' ', self::normKey($value)) ?? self::normKey($value);
        $key = preg_replace('/\s+/', ' ', $key) ?? $key;

        return trim($key);
    }

    /**
     * V191: SQL e normKey er soman — LOWER(TRIM(col)) sudhu
     * ASCII space kete NBSP/ZWSP variant miss korto, tai
     * PHP te known status/type SQL count/filter/lock e
     * hariye jeto (observer leak, closed-quote search,
     * payroll approve deadlock). Unicode space age ' ',
     * Cf strip, tarpor LOWER/TRIM + double-space collapse.
     * Separator '_' kore na — bahirer REPLACE fold ba
     * 'united kingdom' type compare ager motoi cholbe.
     * $column sudhu code er literal column/expr, user
     * input kokhono na.
     */
    public static function sqlNormKey(string $column): string
    {
        if (! preg_match(
            '/^[A-Za-z_][A-Za-z0-9_.]*$|^COALESCE\([A-Za-z_][A-Za-z0-9_.]*, \'\'\)$/',
            $column)) {
            throw new \InvalidArgumentException(
                'sqlNormKey needs a literal column name.');
        }
        // V192: tab/em-space/word-joiner/3+ space variant
        // PHP statusKey te known, SQL e hariye jeto (QA
        // queue, closed target count, delivered QC select).
        // SQLite parser stack er jonno chain choto rakha —
        // common variant-i; double-space collapse 2 bar
        // (4 space porjonto ek hoy).
        $expr = "COALESCE({$column}, '')";
        // V193: newline/CR + baki unicode space o — PHP
        // normKey fold kore, SQL e hariye jeto (QA queue).
        // Chain lomba hole SQLite parser stack overflow —
        // sudhu common newline/CR/VT/FF jog (baki rare
        // unicode space chain e dhore na).
        // V204: ',' fold er depth jayga korte sobcheye rare
        // VT/FF + figure/narrow space + soft-hyphen bad —
        // status/type field e egula pray ashei na, comma
        // legacy lekha te beshi somvab. Parser overflow
        // test e dhora porechilo (aggregate query).
        // V213: en/thin space bad — VT/FF/soft-hyphen er
        // depth jayga (parser overflow test e dhora).
        foreach (["\t", "\n", "\r",
            "\u{00A0}", "\u{2003}", "\u{3000}"] as $space) {
            $expr = "REPLACE({$expr}, '{$space}', ' ')";
        }
        // V213: VT/FF + soft-hyphen o — PHP normKey strip
        // kore, SQL e thakle count/filter hariye jeto.
        // V217: word-joiner o — WJ-only company PHP te
        // blank (heading e naam), SQL e blank na bole
        // name search e milto na.
        foreach (["\x0B", "\x0C", "\u{200B}",
            "\u{200C}", "\u{200D}", "\u{2060}",
            "\u{FEFF}"] as $invisible) {
            $expr = "REPLACE({$expr}, '{$invisible}', '')";
        }
        $expr = "LOWER(TRIM({$expr}))";
        for ($i = 0; $i < 2; $i++) {
            $expr = "REPLACE({$expr}, '  ', ' ')";
        }

        // NULL ager motoi NULL — != / NOT IN er ortho bodlabe na.
        return "CASE WHEN {$column} IS NULL THEN NULL ELSE {$expr} END";
    }

    /** V191: SQL e statusKey — qa_review/needs_correction compare e. */
    public static function sqlStatusKey(string $column): string
    {
        // V206: sob status/type site sqlStatusKey te ashay
        // full sqlNormKey chain exists-subquery te SQLite
        // parser overflow dito (76 test fail). Status/type
        // choto field — common space/invisible-i rakha,
        // rare unicode space bad; punctuation fold thaklo.
        if (! preg_match(
            '/^[A-Za-z_][A-Za-z0-9_.]*$|^COALESCE\([A-Za-z_][A-Za-z0-9_.]*, \'\'\)$/',
            $column)) {
            throw new \InvalidArgumentException(
                'sqlStatusKey needs a literal column name.');
        }
        // V218: COALESCE bad — NULL e REPLACE/TRIM emnitei
        // NULL, CASE o ache; depth 1 komlo thin-space er
        // jayga holo (exists-subquery overflow chilo).
        $expr = $column;
        // V212: CR o — legacy 'closed\r'/'DM-212\r' PHP
        // statusKey te fold, SQL e hariye duplicate/lock
        // faki dito.
        // V215: FF o space — 'closed\x0C' PHP te closed,
        // SQL e new count hoto. ZWNJ invisible list e.
        // V218: thin space o — 'closed\u{2009}' PHP te
        // closed, SQL e open hoye search oracle khulto.
        foreach (["\t", "\n", "\r", "\x0C", "\u{00A0}",
            "\u{2003}", "\u{2009}"] as $space) {
            $expr = "REPLACE({$expr}, '{$space}', ' ')";
        }
        // V213: VT o strip (space na —
        // PHP strip kore, 'qa\x0Breview' -> 'qareview').
        // Legacy 'closed\x0B'/'DM-213\x0B' SQL e hariye
        // count/duplicate-code faki dito.
        // V215: ZWNJ o jog (FF upore space list e).
        // V217: BOM ferot — CSV import status e BOM thakle
        // payroll lock/closed count faki dito (V215 e
        // depth er jonno bad gesilo).
        foreach (["\x0B", "\u{200B}", "\u{200C}",
            "\u{200D}", "\u{2060}", "\u{FEFF}"] as $invisible) {
            $expr = "REPLACE({$expr}, '{$invisible}', '')";
        }
        $expr = "LOWER(TRIM({$expr}))";
        // 'qa   review' -> 'qa_review' (2 bar collapse).
        $expr = "REPLACE(REPLACE({$expr}, '  ', ' '), '  ', ' ')";
        $expr = "CASE WHEN {$column} IS NULL THEN NULL"
            ." ELSE {$expr} END";
        // V194: PHP statusKey er motoi punctuation bad —
        // 'closed.' SQL eo closed.
        // V204: ',' jog. V205: baki ';:!' o — 'closed;'
        // PHP te locked, SQL e open hoye search oracle/
        // count/filter hariye jeto. '?' literal PDO
        // placeholder hobe, tai CHAR(63) (MySQL/SQLite
        // duitai chole). Depth barlo — aggregate query
        // full suite diye parser overflow check hobe.
        // V217: ':' ferot — 'released:'/'closed:' PHP te
        // locked, SQL e open hoye payroll lock + search
        // oracle faki dito (V215 e depth er jonno bad).
        foreach (['.', ',', ';', ':', '!'] as $punct) {
            $expr = "REPLACE({$expr}, '{$punct}', '')";
        }
        $expr = "REPLACE({$expr}, CHAR(63), '')";

        return "REPLACE(REPLACE({$expr}, ' ', '_'), '-', '_')";
    }

    /**
     * V207: target month key — legacy/import row te
     * '2027-01;' / '2027-01.' thakle sqlNormKey diye
     * mile na, page e Invalid month / target 0, save e
     * duplicate row banto. Month e digit ar '-' chara
     * punctuation thakar kotha na, sob bad. PHP ar SQL
     * ek-i set, '?' CHAR(63) diye (sqlStatusKey moto).
     */
    public static function monthKey(?string $value): string
    {
        // V208: separator '.'/'/' hole ('2027.01') dot bad
        // diye '202701' hoto, Invalid month + duplicate.
        // Separator '-' kore, sesher '-' (trailing dot
        // theke) kete dao — SQL eo ek-i.
        $key = str_replace(['.', '/'], '-',
            str_replace([',', ';', ':', '!', '?'], '',
                self::normKey($value)));
        // V212: internal space ('2027 - 03' import lekha)
        // Invalid month + duplicate banto — month e space
        // thakar kotha na, sob bad. SQL eo ek-i.
        $key = str_replace(' ', '', $key);

        // V211: double trailing dot ('2027-01..') theke
        // '--' hoto, ekta katai Invalid month + duplicate
        // thakto. Internal '--' o ekta, sesher sob '-' bad.
        $key = preg_replace('/-{2,}/', '-', $key) ?? $key;
        $key = preg_replace('/-+$/', '', $key) ?? $key;
        // V210: single-digit month ('2027-1') canonical
        // '2027-01' er sathe milto na — page e Invalid
        // month, save e duplicate row. SQL eo ek-i pad.
        return preg_replace('/^(\d{4})-(\d)$/', '$1-0$2', $key) ?? $key;
    }

    /**
     * V208: month/email er choto chain — full sqlNormKey
     * CASE e 3 copy hole SQLite parser overflow (test e
     * dhora). sqlStatusKey er moto common space/invisible-i.
     */
    private static function sqlShortNormKey(string $column): string
    {
        if (! preg_match(
            '/^[A-Za-z_][A-Za-z0-9_.]*$|^COALESCE\([A-Za-z_][A-Za-z0-9_.]*, \'\'\)$/',
            $column)) {
            throw new \InvalidArgumentException(
                'sqlShortNormKey needs a literal column name.');
        }
        $expr = "COALESCE({$column}, '')";
        // V212: CR o — legacy email seshe CR thakle dedupe
        // milto na, duplicate lead banto.
        foreach (["\t", "\n", "\r", "\u{00A0}"] as $space) {
            $expr = "REPLACE({$expr}, '{$space}', ' ')";
        }
        // V213: VT/FF/ZWNJ o (sqlStatusKey moto).
        // V217: BOM ferot — CSV import email e BOM thakle
        // dedupe/lookup miss e duplicate lead/account
        // banto (V215 e depth er jonno bad gesilo).
        foreach (["\x0B", "\x0C", "\u{200B}",
            "\u{200C}", "\u{200D}", "\u{FEFF}"] as $invisible) {
            $expr = "REPLACE({$expr}, '{$invisible}', '')";
        }
        $expr = "LOWER(TRIM({$expr}))";

        return "CASE WHEN {$column} IS NULL THEN NULL"
            ." ELSE {$expr} END";
    }

    public static function sqlMonthKey(string $column): string
    {
        // V210: pad chain er depth jayga korte month er
        // base chain aro choto — tab/NBSP/em-space + ZWSP/
        // BOM-i (newline/rare unicode month e ashe na,
        // PHP monthKey te fold hobe). Full short chain +
        // pad e SQLite parser overflow (test e dhora).
        if (! preg_match(
            '/^[A-Za-z_][A-Za-z0-9_.]*$|^COALESCE\([A-Za-z_][A-Za-z0-9_.]*, \'\'\)$/',
            $column)) {
            throw new \InvalidArgumentException(
                'sqlMonthKey needs a literal column name.');
        }
        $expr = "COALESCE({$column}, '')";
        // V212: CR o — '2027-03\r' duplicate target banto.
        // V213: tab month e rare, depth er jonno bad
        // (PHP monthKey te fold hobe). Newline thaklo (V211).
        foreach (["\n", "\r", "\u{00A0}"] as $space) {
            $expr = "REPLACE({$expr}, '{$space}', ' ')";
        }
        // V213: ZWJ/word-joiner/ZWNJ/VT/FF o — month seshe
        // thakle duplicate target banto (PHP strip kore).
        // FF month e bad diye newline er depth kinlam.
        foreach (["\x0B", "\u{200B}",
            "\u{200D}", "\u{FEFF}"] as $invisible) {
            $expr = "REPLACE({$expr}, '{$invisible}', '')";
        }
        // V212: internal space o bad ('2027 - 03') — PHP
        // monthKey moto. Space strip er pore TRIM redundant,
        // depth bachate bad (parser overflow test e dhora).
        $expr = "REPLACE({$expr}, ' ', '')";
        // V213: LOWER bad — month digit/'-' i, letter thakle
        // canonical compare emnitei milbe na, depth bachlo.
        $expr = "CASE WHEN {$column} IS NULL THEN NULL"
            ." ELSE {$expr} END";
        foreach ([',', ';', ':', '!'] as $punct) {
            $expr = "REPLACE({$expr}, '{$punct}', '')";
        }
        $expr = "REPLACE({$expr}, CHAR(63), '')";
        $expr = "REPLACE(REPLACE({$expr}, '.', '-'), '/', '-')";
        // V211: '--' collapse 2 bar (double/triple trailing
        // dot, internal double hyphen) — PHP monthKey moto.
        // V213: collapse ekbar — double trailing dot e
        // jothesto, triple dot PHP te fold (depth).
        $expr = "REPLACE({$expr}, '--', '-')";
        // Trailing dot theke seshe '-' — ekta katai jothesto
        // (PHP rtrim er sathe mile, '2027-01.' form).
        // NULL hole CASE false, NULL-i thakbe.
        $expr = "CASE WHEN {$expr} LIKE '%-'"
            ." THEN SUBSTR({$expr}, 1, LENGTH({$expr}) - 1)"
            ." ELSE {$expr} END";
        // V210: single-digit month pad ('2027-1' ->
        // '2027-01'). Length 6 holei '-' er pore '0' —
        // canonical 7-char month e haat pore na. Digit
        // REPLACE chain (12) e parser overflow hoise,
        // length-guard CASE depth kom rakhe.
        return "CASE WHEN LENGTH({$expr}) = 6"
            ." THEN REPLACE({$expr}, '-', '-0')"
            ." ELSE {$expr} END";
    }

    /**
     * V207: email key — legacy/import row te seshe ';'
     * thakle dedupe/lookup mile na, duplicate lead
     * banto. '.' bad na: a.b@ ar ab@ alada mailbox
     * hote pare. Baki ,;:!? email e thake na.
     */
    public static function emailKey(?string $value): string
    {
        // V208: domain seshe dot (FQDN 'example.com.')
        // ek-i mailbox — sesher dot bad, majher dot
        // (a.b@) thakbe.
        // V210: double dot ('example.com..') legacy row
        // teo duplicate lead banto. V211: triple dot o —
        // sesher sob dot bad, majher dot (a.b@) thakbe.
        $key = str_replace([',', ';', ':', '!', '?'], '',
            self::normKey($value));
        // V213: leading dot / @ er pashe dot invalid mailbox
        // syntax — legacy '.buyer@'/'buyer.@' duplicate lead
        // banto. Majher dot (a.b@) thakbe.
        $key = preg_replace('/\.+@/', '@', $key) ?? $key;
        $key = preg_replace('/@\.+/', '@', $key) ?? $key;

        return trim($key, '.');
    }

    public static function sqlEmailKey(string $column): string
    {
        $expr = self::sqlShortNormKey($column);
        // V215: ':'/'!' o — legacy email seshe thakle
        // PHP emailKey bad dey, SQL miss e duplicate lead.
        foreach ([',', ';', ':', '!'] as $punct) {
            $expr = "REPLACE({$expr}, '{$punct}', '')";
        }
        $expr = "REPLACE({$expr}, CHAR(63), '')";

        // V211: '..' collapse 3 bar — jekono lomba trailing
        // dot run ekta dot e name, tarpor single strip.
        // CASE copy komlo bole parser depth o kom.
        // V213: collapse 2 bar — triple/quadruple trailing
        // dot eo ekta dot e name (depth bachlo).
        $expr = "REPLACE(REPLACE({$expr}, '..', '.'), '..', '.')";
        // V213: @ er pasher dot + leading dot o (PHP moto).
        $expr = "REPLACE(REPLACE({$expr}, '.@', '@'), '@.', '@')";
        $expr = "CASE WHEN {$expr} LIKE '.%'"
            ." THEN SUBSTR({$expr}, 2) ELSE {$expr} END";

        return "CASE WHEN {$expr} LIKE '%.'"
            ." THEN SUBSTR({$expr}, 1, LENGTH({$expr}) - 1)"
            ." ELSE {$expr} END";
    }

    /**
     * V210: employee_code key — legacy 'DM-210;' ar
     * 'DM-210' ek-i code, import lookup e mile na bole
     * dujon ek code peye jeto, mention eo milto na.
     * statusKey fold-i (punctuation bad, space/hyphen '_').
     */
    public static function codeKey(?string $value): string
    {
        return self::statusKey($value);
    }

    public static function sqlCodeKey(string $column): string
    {
        return self::sqlStatusKey($column);
    }

    /**
     * V166: ek-i desh er alada lekha (UK/England/United
     * Kingdom, USA/America, KSA/Saudi) alada key baniye
     * duplicate lead/note/partner/shipment banto, graph/
     * target split hoto. Sob jaygay ek-i shared alias map —
     * age BdMarket page ar controller e alada copy chilo,
     * Sales dedupe e chiloi na.
     * V167: alias map const e — search eo ek-i set.
     */
    private const COUNTRY_ALIASES = [
        'uk' => 'united kingdom',
        'u.k' => 'united kingdom',
        'u k' => 'united kingdom',
        'great britain' => 'united kingdom',
        'britain' => 'united kingdom',
        'england' => 'united kingdom',
        'scotland' => 'united kingdom',
        'wales' => 'united kingdom',
        'northern ireland' => 'united kingdom',
        'uae' => 'united arab emirates',
        'u.a.e' => 'united arab emirates',
        'u a e' => 'united arab emirates',
        'emirates' => 'united arab emirates',
        'usa' => 'united states',
        'u.s.a' => 'united states',
        'u s a' => 'united states',
        'us' => 'united states',
        'u.s' => 'united states',
        'u s' => 'united states',
        'america' => 'united states',
        'united states of america' => 'united states',
        'ksa' => 'saudi arabia',
        'saudi' => 'saudi arabia',
        'kingdom of saudi arabia' => 'saudi arabia',
        'holland' => 'netherlands',
        'bd' => 'bangladesh',
        // V177: ISO code lekha country (FR/MY/SA...) canonical
        // name er sathe milto na — local phone e button asto
        // na, dedupe/search o alada hoto.
        'gb' => 'united kingdom',
        'ca' => 'canada',
        'my' => 'malaysia',
        'sa' => 'saudi arabia',
        // V181: AE code UAE er sathe milto na.
        'ae' => 'united arab emirates',
        'qa' => 'qatar',
        'kw' => 'kuwait',
        'om' => 'oman',
        'bh' => 'bahrain',
        'fr' => 'france',
        'au' => 'australia',
        'nl' => 'netherlands',
        'de' => 'germany',
        'sg' => 'singapore',
        'in' => 'india',
        'pk' => 'pakistan',
        'np' => 'nepal',
        'lk' => 'sri lanka',
        'it' => 'italy',
        'es' => 'spain',
        'at' => 'austria',
        'bg' => 'bulgaria',
        'hr' => 'croatia',
        'ro' => 'romania',
        'sk' => 'slovakia',
        'si' => 'slovenia',
        'czechia' => 'czech republic',
        'cz' => 'czech republic',
        // V180: PhoneKey local map e thaka baki EU code —
        // search/dedupe e PL != Poland hoto.
        'pl' => 'poland', 'ee' => 'estonia',
        'ie' => 'ireland', 'gr' => 'greece',
        'hu' => 'hungary', 'lt' => 'lithuania',
        'mt' => 'malta', 'cy' => 'cyprus',
        'lu' => 'luxembourg', 'be' => 'belgium',
        'ch' => 'switzerland', 'se' => 'sweden',
        'fi' => 'finland', 'pt' => 'portugal',
        'dk' => 'denmark', 'no' => 'norway',
        'lv' => 'latvia',
        // V185: phone-length guard thaka desh gulor ISO
        // code-i baki chilo (ID/MM V184, NZ V183, RS/KH
        // V182) — search/dedupe e ID != Indonesia hoto.
        'id' => 'indonesia', 'mm' => 'myanmar',
        'nz' => 'new zealand', 'rs' => 'serbia',
        'kh' => 'cambodia',
        // V192: buyer market er common alada lekha — Korea/
        // South Korea, Viet Nam/Vietnam, Burma/Myanmar,
        // Macedonia/North Macedonia alada key baniye BD
        // target actual/filter/duplicate split korto.
        'korea' => 'south korea',
        'republic of korea' => 'south korea',
        'kr' => 'south korea',
        'viet nam' => 'vietnam',
        'vn' => 'vietnam',
        'burma' => 'myanmar',
        'macedonia' => 'north macedonia',
        'mk' => 'north macedonia',
        // V195: China/Russia/Kazakhstan ISO code.
        'cn' => 'china', 'ru' => 'russia', 'kz' => 'kazakhstan',
        'ivory coast' => 'ivory coast',
        "cote d'ivoire" => 'ivory coast',
        'côte d’ivoire' => 'ivory coast',
    ];

    public static function countryKey(?string $value): string
    {
        // V167: "U.K" / "united-kingdom" / "england."
        // punctuation er jonno alias milto na — normKey
        // na bodle ekhanei '-'/'_' space, sesher '.'
        // bad, tarpor alias map.
        $key = str_replace(['-', '_'], ' ', self::normKey($value));
        // V208: 'Malaysia;'/'U.K;' sesher punctuation e
        // alias/target mile na, duplicate row banto.
        // V213: '(Canada)' bracket variant o ek-i desh —
        // duplicate lead/shipment + WhatsApp button hariye jeto.
        // V217: CSV quote shoho desh ('"Canada"', curly
        // quote) o ek-i — duplicate target, actual 0.
        $key = trim(preg_replace('/\s+/', ' ', $key) ?? $key,
            " .,;:!?()[]{}<>\"'\u{2018}\u{2019}\u{201C}\u{201D}");

        return self::COUNTRY_ALIASES[$key] ?? $key;
    }

    /**
     * V167: search er jonno ek-i desher sob lekha
     * (canonical shoho). Alias group na hole faka —
     * sadharon search e extra OR lagbe na.
     */
    public static function countryAliases(?string $value): array
    {
        $canonical = self::countryKey($value);
        $aliases = array_keys(array_filter(
            self::COUNTRY_ALIASES,
            fn ($target) => $target === $canonical));

        return $aliases === [] ? [] : [...$aliases, $canonical];
    }
}

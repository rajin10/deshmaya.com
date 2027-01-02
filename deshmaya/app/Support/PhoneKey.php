<?php

namespace App\Support;

/**
 * V166: phone canonical key ek jaygay. Age quote/contact
 * form e alada copy chilo, Sales WhatsApp/Call button e
 * country-i jeto na — Saudi local number (050...) BD
 * landline bhebe wa.me/880... hoye price reply BD
 * stranger er kache jete parto, UK/MY/US local e button-i
 * asto na. Dedupe ar button ek-i hisab use korbe.
 */
class PhoneKey
{
    /**
     * Country jana thakle bare local number ke international
     * digit e nao. Country na janle guess na (null).
     * BD ekhane na — canonical() te alada.
     */
    public static function localToIntl(
        string $digits, ?string $country,
    ): ?string {
        $key = TextGuard::countryKey($country);
        // V175: buyer country code likhle (PL/EE/IE...) o
        // map milbe — TextGuard alias e egulo nai.
        $key = [
            'pl' => 'poland', 'ee' => 'estonia',
            'ie' => 'ireland', 'gr' => 'greece',
            'hu' => 'hungary', 'lt' => 'lithuania',
            'mt' => 'malta', 'cy' => 'cyprus',
            'lu' => 'luxembourg',
            // V176: baki EU buyer desh o.
            'be' => 'belgium', 'ch' => 'switzerland',
            'se' => 'sweden', 'fi' => 'finland',
            'pt' => 'portugal', 'cz' => 'czech republic',
            'czechia' => 'czech republic',
            'dk' => 'denmark', 'no' => 'norway',
            'lv' => 'latvia',
        ][$key] ?? $key;
        // [pattern, code, trunk-0 bad jabe kina]
        $map = [
            'united kingdom' => ['/^0\d{10}$/', '44', true],
            'united states' => ['/^[2-9]\d{2}[2-9]\d{6}$/', '1', false],
            'canada' => ['/^[2-9]\d{2}[2-9]\d{6}$/', '1', false],
            'malaysia' => ['/^01\d{8,9}$/', '60', true],
            'saudi arabia' => ['/^05\d{8}$/', '966', true],
            'united arab emirates' => ['/^05\d{8}$/', '971', true],
            // V166: baki Gulf — bare 8-digit, trunk nai.
            'qatar' => ['/^[3-9]\d{7}$/', '974', false],
            'kuwait' => ['/^[569]\d{7}$/', '965', false],
            'oman' => ['/^[79]\d{7}$/', '968', false],
            'bahrain' => ['/^[36]\d{7}$/', '973', false],
            'france' => ['/^0[1-9]\d{8}$/', '33', true],
            'australia' => ['/^0[23478]\d{8}$/', '61', true],
            'netherlands' => ['/^0[1-9]\d{8}$/', '31', true],
            'germany' => ['/^01[567]\d{8,9}$/', '49', true],
            'singapore' => ['/^[89]\d{7}$/', '65', false],
            'india' => ['/^[6-9]\d{9}$/', '91', false],
            // V195: China/Russia bare local vul desher
            // WhatsApp hoto (US +1 / invalid).
            'china' => ['/^1[3-9]\d{9}$/', '86', false],
            'russia' => ['/^8[3-9]\d{9}$/', '7', true],
            'kazakhstan' => ['/^8[37]\d{9}$/', '7', true],
            'pakistan' => ['/^03\d{9}$/', '92', true],
            'nepal' => ['/^9[78]\d{8}$/', '977', false],
            'sri lanka' => ['/^07\d{8}$/', '94', true],
            'italy' => ['/^3\d{9}$/', '39', false],
            'spain' => ['/^[67]\d{8}$/', '34', false],
            // V175: EU buyer domestic number e WhatsApp/Call
            // button asto na (country jana thakleo). PL/GR/
            // EE/MT/CY/LU trunk nai, IE trunk 0, LT trunk 8,
            // HU trunk 06 (niche 2 digit bad).
            'poland' => ['/^[1-9]\d{8}$/', '48', false],
            'estonia' => ['/^5\d{6,7}$/', '372', false],
            'ireland' => ['/^08[2356789]\d{7}$/', '353', true],
            'greece' => ['/^69\d{8}$/', '30', false],
            'hungary' => ['/^06(?:20|30|50|70)\d{7}$/', '36', true],
            'lithuania' => ['/^86\d{7}$/', '370', true],
            'malta' => ['/^[79]\d{7}$/', '356', false],
            'cyprus' => ['/^9\d{7}$/', '357', false],
            'luxembourg' => ['/^6(?:21|61|91)\d{6}$/', '352', false],
            // V176: baki EU buyer desher domestic number eo
            // button asto na. BE/CH/SE/FI trunk 0, PT/CZ/
            // DK/NO/LV trunk nai — mobile shape-i sudhu.
            'belgium' => ['/^04[6-9]\d{7}$/', '32', true],
            'switzerland' => ['/^07[5-9]\d{7}$/', '41', true],
            'sweden' => ['/^07[02369]\d{7}$/', '46', true],
            'finland' => ['/^0(?:40|41|42|44|45|46|49|50)\d{7}$/', '358', true],
            'portugal' => ['/^9[1236]\d{7}$/', '351', false],
            'czech republic' => ['/^[67]\d{8}$/', '420', false],
            'denmark' => ['/^[2-9]\d{7}$/', '45', false],
            'norway' => ['/^[49]\d{7}$/', '47', false],
            'latvia' => ['/^2\d{7}$/', '371', false],
            // V177: baki EU buyer desh (AT/BG/HR/RO/SK/SI)
            // domestic number eo button asto na. Sob trunk
            // 0, mobile shape-i sudhu.
            'austria' => ['/^06\d{8,9}$/', '43', true],
            'bulgaria' => ['/^08[7-9]\d{7}$/', '359', true],
            'croatia' => ['/^09[1-9]\d{7,8}$/', '385', true],
            'romania' => ['/^07\d{8}$/', '40', true],
            'slovakia' => ['/^09\d{8}$/', '421', true],
            'slovenia' => ['/^0(?:31|40|41|51|64|68|70|71)\d{6}$/', '386', true],
        ];
        if (! isset($map[$key])) {
            return null;
        }
        [$pattern, $code, $stripTrunk] = $map[$key];
        if (preg_match($pattern, $digits) !== 1) {
            // V171: landline local lekha (MY 03..., SA 011...,
            // ES 9..., IT 06..., DE 030..., AE 04...) intl
            // lekhar sathe dedupe milto na — duplicate lead.
            $landline = [
                'malaysia' => '/^0[3-9]\\d{7,8}$/',
                'saudi arabia' => '/^0(?:11|12|13|14|16|17|21|31|41|51)\\d{7}$/',
                'spain' => '/^9\\d{8}$/',
                'italy' => '/^0\\d{8,9}$/',
                'germany' => '/^0[2-9]\\d{7,10}$/',
                'united arab emirates' => '/^0[24679]\\d{7}$/',
                // V197: KW/OM/BH/SG landline bare local e
                // WhatsApp/Call asto na, dedupe o milto na.
                'kuwait' => '/^2\d{7}$/',
                'oman' => '/^2[456]\d{6}$/',
                'bahrain' => '/^17\d{6}$/',
                'singapore' => '/^6\d{7}$/',
            ];
            if (! isset($landline[$key])
                || preg_match($landline[$key], $digits) !== 1) {
                return null;
            }
            // Italy landline e trunk 0 intl eo thake.
            // V197: KW/OM/BH/SG landline eo trunk nai.
            $stripTrunk = ! in_array($key, ['italy', 'spain',
                'kuwait', 'oman', 'bahrain', 'singapore'], true);
        }

        // V175: Hungary trunk 06 — 2 digit bad, 1 na.
        $strip = $stripTrunk ? ($key === 'hungary' ? 2 : 1) : 0;

        return $code.substr($digits, $strip);
    }

    /**
     * Dedupe key: ek-i number er sob lekha (local/intl,
     * trunk-0, ext, 00) ek-i key pabe.
     */
    public static function canonical(
        ?string $value, ?string $country = null,
    ): ?string {
        if (! filled($value)) {
            return null;
        }
        // V164: ext shoho/chara ek-i number.
        $digits = preg_replace('/\D+/', '', preg_replace(
            '/\(\s*0\s*\)/', '',
            preg_replace(
                '/(?:\bext\.?|\bextension|#|\bx)\s*\d{1,6}\s*$/i',
                '',
                ContactGuard::normalize((string) $value))));
        $digits = str_starts_with($digits, '00')
            ? substr($digits, 2) : $digits;

        // BD: +880 017.. / 017.. / +88017.. sob ek-i.
        if (preg_match('/^8800(1[3-9]\d{8})$/', $digits, $m)) {
            return '880'.$m[1];
        }
        if (preg_match('/^8801[3-9]\d{8}$/', $digits)) {
            return $digits;
        }
        if (preg_match('/^01[3-9]\d{8}$/', $digits)) {
            // BD mobile shape UK local shape er satheo mile
            // (017... 11 digit) — destination UK holeo BD
            // number-i dhora hobe (ager behaviour). Sudhu
            // Malaysia hole MY local (012..).
            if (TextGuard::countryKey($country) === 'malaysia') {
                return self::localToIntl($digits, $country)
                    ?? '880'.substr($digits, 1);
            }

            return '880'.substr($digits, 1);
        }
        // BD landline: 02.. ar +8802../+880 02.. ek-i.
        // Country onno desh hole local ta sei desher.
        if (preg_match('/^8800?([2-9]\d{6,9})$/', $digits, $m)) {
            return '880'.$m[1];
        }
        if (preg_match('/^0[2-9]\d{6,9}$/', $digits)) {
            $local = self::localToIntl($digits, $country);
            if ($local !== null) {
                return $local;
            }
            $key = TextGuard::countryKey($country);
            // V162 intent: Dhaka 02 landline destination
            // onno desh holeo BD number-i (buyer er BD
            // office). Baki area code (05/06/04...) onno
            // desher local er sathe mile bole country
            // BD/faka na hole guess na.
            if ($key === '' || $key === 'bangladesh'
                || preg_match('/^02\d{8}$/', $digits) === 1) {
                return '880'.substr($digits, 1);
            }

            return $digits;
        }

        // Country-gated bare local (UK/US/MY/Gulf...).
        $local = self::localToIntl($digits, $country);
        if ($local !== null) {
            return $local;
        }

        // V175: Hungary +36 06 20.. ar Lithuania +370 8 6..
        // trunk shoho lekha local form er sathe ek-i key.
        if (str_starts_with($digits, '3606')) {
            $digits = '36'.substr($digits, 4);
        } elseif (str_starts_with($digits, '3708')) {
            $digits = '370'.substr($digits, 4);
        }

        // V161: +44 (0)7700.. ar +44 7700.. ek-i — porichito
        // trunk-0 desh code er pore 0 bad (Italy 39 na).
        foreach (['886', '977', '972', '966', '971', '856', '855',
            '421', '386', '385', '381', '380', '359',
            '353', '358', '254', '233', '234', '212',
            '95', '94', '93', '92', '91', '90', '86', '84', '82', '81', '66', '63',
            '62', '64', '61', '60', '49', '46', '44',
            '43', '41', '40', '33', '32', '31', '27', '20'] as $code) {
            if (str_starts_with($digits, $code.'0')) {
                $digits = $code.substr($digits, strlen($code) + 1);
                break;
            }
        }

        return $digits;
    }
}

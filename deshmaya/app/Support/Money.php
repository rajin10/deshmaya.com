<?php
namespace App\Support;
/** Money arithmetic in integer poisha; storage decimal(12,2) strings. */
class Money {
    public static function minor(mixed $v): int {
        $s = trim((string) ($v ?? '0'));
        // V100: "5e4" passes numeric validation but (int)"5e4"
        // is 5 — salary/payment silently became 5.00 not 50000.
        // V152: ".5e2" scientific form regex e porto na, manual
        // split e 0.05 hoye jeto (50.00 er bodle).
        if (preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)[eE][+-]?\d+$/', $s)) {
            $s = number_format((float) $s, 2, '.', '');
        }
        $neg = str_starts_with($s,'-');
        $s = ltrim($s,'-+'); [$w,$f] = array_pad(explode('.',$s,2),2,'');
        $minor = ((int) ($w === '' ? 0 : $w)) * 100 + (int) str_pad(substr($f,0,2),2,'0');
        if (isset($f[2]) && (int) $f[2] >= 5) $minor++;
        return $neg ? -$minor : $minor;
    }
    public static function str(int $minor): string {
        $sign = $minor < 0 ? '-' : ''; $a = abs($minor);
        return $sign.intdiv($a,100).'.'.str_pad((string)($a%100),2,'0',STR_PAD_LEFT);
    }
    public static function add(mixed ...$vs): string { return self::str(array_sum(array_map(fn($v)=>self::minor($v),$vs))); }
    public static function sub(mixed $a, mixed $b): string { return self::str(self::minor($a)-self::minor($b)); }
    public static function mul(mixed $a, float $factor): string { return self::str((int) round(self::minor($a)*$factor)); }
    public static function maxZero(mixed $v): string { return self::str(max(0,self::minor($v))); }
    /** Display only: thousands separator, exact minor units.
     *  str() stays comma-free for arithmetic round-trips. */
    public static function display(mixed $v): string {
        $minor = self::minor($v);
        $sign = $minor < 0 ? '-' : ''; $a = abs($minor);
        return $sign.number_format(intdiv($a,100)).'.'
            .str_pad((string)($a%100),2,'0',STR_PAD_LEFT);
    }
    public static function format(mixed $v, string $currency='BDT'): string {
        return $currency.' '.number_format(self::minor($v)/100,2);
    }
}

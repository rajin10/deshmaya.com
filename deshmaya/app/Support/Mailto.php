<?php

namespace App\Support;

/**
 * V159: mailto recipient segment encode. Age sudhu
 * % ? # & space encode hoto — legacy email e comma/
 * semicolon thakle mail client duita recipient
 * bosato, price reply onno address eo chole jeto.
 * @ . - _ + thakbe, baki separator/control encode.
 */
class Mailto
{
    public static function href(?string $email, ?string $subject = null): string
    {
        $safe = strtr((string) $email, [
            '%' => '%25', '?' => '%3F', '#' => '%23',
            '&' => '%26', ' ' => '%20', ',' => '%2C',
            ';' => '%3B', '/' => '%2F', '"' => '%22',
            '<' => '%3C', '>' => '%3E', '\\' => '%5C',
            '^' => '%5E', '`' => '%60', '{' => '%7B',
            '|' => '%7C', '}' => '%7D', "\r" => '%0D',
            "\n" => '%0A', "\t" => '%09',
        ]);
        $href = 'mailto:'.$safe;
        if ($subject !== null && $subject !== '') {
            $href .= '?subject='.rawurlencode($subject);
        }

        return $href;
    }
}

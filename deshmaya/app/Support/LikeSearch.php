<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Literal "contains" search for the dashboards.
 *
 * A typed % or _ must search for that character, not act as a LIKE
 * wildcard ("%" alone matched every row). '!' is the escape
 * character because it behaves the same in MySQL and SQLite,
 * unlike a backslash. The column name is a hardcoded literal at
 * every call site and is validated before it reaches whereRaw;
 * the search term itself is always a bound parameter.
 */
class LikeSearch
{
    public static function pattern(string $term): string
    {
        return '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    public static function apply(mixed $query, string $column, string $term, string $boolean = 'and'): mixed
    {
        if (preg_match('/^[a-z_]+(\.[a-z_]+)?$/', $column) !== 1
            || ! in_array($boolean, ['and', 'or'], true)) {
            throw new InvalidArgumentException('Invalid LIKE search column or boolean.');
        }

        return $query->whereRaw("{$column} like ? escape '!'", [self::pattern($term)], $boolean);
    }
}

<?php

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * "Contains" searches where what the buyer typed is text, never a pattern: "100%" finds "100% cotton" and "%%"
 * finds nothing. The escape character is written into the query, since MySQL and SQLite disagree on a default.
 */
final class Like
{
    private const ESCAPE = '!';

    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @param  string  $column  a column named in code, never from input
     * @return TBuilder
     */
    public static function contains(Builder $query, string $column, string $term, string $boolean = 'and'): Builder
    {
        return $query->whereRaw("{$column} like ? escape '".self::ESCAPE."'", ['%'.self::escape($term).'%'], $boolean);
    }

    /**
     * Best matches first: the name itself, then names starting with it, then the rest ("Kampala" the district
     * before "Kampala central" before "Old Kampala"). Order by name after it for a stable list.
     *
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $query
     * @param  string  $column  a column named in code, never from input
     * @return TBuilder
     */
    public static function orderByMatch(Builder $query, string $column, string $term): Builder
    {
        $lower = mb_strtolower(trim($term));

        return $query->orderByRaw(
            "case when lower({$column}) = ? then 0 when lower({$column}) like ? escape '".self::ESCAPE."' then 1 else 2 end",
            [$lower, self::escape($lower).'%'],
        );
    }

    private static function escape(string $term): string
    {
        return str_replace([self::ESCAPE, '%', '_'], [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'], trim($term));
    }
}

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
        $escaped = str_replace([self::ESCAPE, '%', '_'], [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'], trim($term));

        return $query->whereRaw("{$column} like ? escape '".self::ESCAPE."'", ['%'.$escaped.'%'], $boolean);
    }
}

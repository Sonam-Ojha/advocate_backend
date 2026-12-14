<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Portable, case-insensitive "contains" search (SQLite and MySQL 8):
 * LOWER(column) LIKE ? ESCAPE '!' with %, _ and ! in the term escaped.
 */
final class Like
{
    public static function pattern(string $term): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($term)).'%';
    }

    /**
     * Adds "(col1 LIKE term OR col2 LIKE term …)" to the query.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  array<int, string>  $columns  qualified column names (no user input)
     */
    public static function any(Builder $query, array $columns, string $term): void
    {
        $pattern = self::pattern($term);
        $query->where(function (Builder $w) use ($columns, $pattern) {
            foreach ($columns as $column) {
                $w->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }
}

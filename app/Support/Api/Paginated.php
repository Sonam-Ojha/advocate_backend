<?php

namespace App\Support\Api;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;

/**
 * Paginated list payload: `{items: [...], pagination: {page, per_page, total, last_page}}`.
 * Kept inside `data` so both apps read lists the same way as other payloads.
 */
final class Paginated
{
    /**
     * @param  callable(mixed): array<string, mixed>  $map
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public static function make(LengthAwarePaginator $paginator, callable $map): array
    {
        return [
            'items' => array_map($map, $paginator->items()),
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => max(1, $paginator->lastPage()),
            ],
        ];
    }

    public static function perPage(Request $request): int
    {
        $default = (int) config('legalworkspace.practice.per_page', 15);
        $max = (int) config('legalworkspace.practice.max_per_page', 50);
        $value = (int) $request->query('per_page', (string) $default);

        return max(1, min($max, $value ?: $default));
    }
}

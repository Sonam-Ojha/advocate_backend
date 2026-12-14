<?php

namespace App\Services\Search;

use App\Services\Preferences\Capabilities;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/** Shared helpers of the search providers: portable escaped LIKE and the item shape. */
abstract class BaseProvider implements SearchProvider
{
    public function roles(): array
    {
        return [Capabilities::ADVOCATE];
    }

    public function prepare(Collection $rows, Capabilities $can): void {}

    /**
     * Adds "LOWER(col) LIKE term" alternatives inside an existing where group (wildcards escaped,
     * SQLite and MySQL alike; see App\Support\Like).
     *
     * @param  Builder<Model>|\Illuminate\Database\Query\Builder  $where
     * @param  array<int, string>  $columns  qualified column names (never user input)
     */
    protected function orLike($where, array $columns, string $term): void
    {
        $pattern = Like::pattern($term);
        foreach ($columns as $column) {
            $where->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$pattern]);
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $link
     * @return array{type: string, uuid: string, title: string, subtitle: string|null, meta: array<string, mixed>, link: array<string, string>}
     */
    protected function make(string $uuid, string $title, ?string $subtitle, array $meta, array $link): array
    {
        return [
            'type' => $this->type(),
            'uuid' => $uuid,
            'title' => $title,
            'subtitle' => $subtitle !== null && $subtitle !== '' ? $subtitle : null,
            'meta' => $meta,
            'link' => $link,
        ];
    }
}

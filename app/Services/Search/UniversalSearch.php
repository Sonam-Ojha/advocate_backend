<?php

namespace App\Services\Search;

use App\Services\Preferences\Capabilities;
use App\Services\Search\Providers\AdvocateSearch;
use App\Services\Search\Providers\CaseSearch;
use App\Services\Search\Providers\ChatSearch;
use App\Services\Search\Providers\ClientSearch;
use App\Services\Search\Providers\DocumentSearch;
use App\Services\Search\Providers\GroupSearch;
use App\Services\Search\Providers\HearingSearch;
use App\Services\Search\Providers\LibrarySearch;
use App\Services\Search\Providers\NoteSearch;
use App\Services\Search\Providers\PostSearch;
use App\Services\Search\Providers\ReferralSearch;
use App\Services\Search\Providers\TaskSearch;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Collection;

/**
 * Universal search (Phase 15, D5): database LIKE queries (no external search service) over the
 * modules the person can already open, one provider per result type, each going through its
 * module's access service only. Advocates and clients have their own types; the Super Admin has
 * none. Recent searches are kept on the device, never here; highlighting is done by the clients.
 */
class UniversalSearch
{
    /** Provider classes in display order. */
    public const PROVIDERS = [
        CaseSearch::class, ClientSearch::class, HearingSearch::class, TaskSearch::class, DocumentSearch::class,
        NoteSearch::class, AdvocateSearch::class, ReferralSearch::class, ChatSearch::class, GroupSearch::class,
        PostSearch::class, LibrarySearch::class,
    ];

    /** @return array<int, SearchProvider> the providers of the person's role */
    public function providers(Capabilities $can): array
    {
        return array_values(array_filter(
            array_map(fn (string $class) => app($class), self::PROVIDERS),
            fn (SearchProvider $provider) => in_array($can->role, $provider->roles(), true),
        ));
    }

    /** @return array<int, string> */
    public function types(Capabilities $can): array
    {
        return array_map(fn (SearchProvider $provider) => $provider->type(), $this->providers($can));
    }

    /**
     * Without a type: the first results of every type that has any.
     *
     * @return array{query: string, groups: array<int, array{type: string, total: int, items: array<int, mixed>}>}
     */
    public function overview(Capabilities $can, string $term): array
    {
        $limit = (int) config('legalworkspace.search.group_size', 5);
        $groups = [];
        foreach ($this->providers($can) as $provider) {
            if (! $provider->available($can)) {
                continue;
            }
            $rows = $provider->query($can, $term)->limit($limit + 1)->get();
            if ($rows->isEmpty()) {
                continue;
            }
            // Count only when there are more rows than shown.
            $total = $rows->count() > $limit ? $provider->query($can, $term)->count() : $rows->count();
            $groups[] = ['type' => $provider->type(), 'total' => $total, 'items' => $this->items($provider, $rows->take($limit)->values(), $can)];
        }

        return ['query' => $term, 'groups' => $groups];
    }

    /**
     * One type, paginated.
     *
     * @return array{query: string, type: string, items: array<int, mixed>, pagination: array<string, int>}
     */
    public function page(Capabilities $can, string $term, string $type, int $page, int $perPage): array
    {
        $provider = collect($this->providers($can))->first(fn (SearchProvider $p) => $p->type() === $type);
        if ($provider === null || ! $provider->available($can)) {
            return ['query' => $term, 'type' => $type, 'items' => [],
                'pagination' => ['page' => 1, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1]];
        }

        $paginator = $provider->query($can, $term)->paginate($perPage, ['*'], 'page', $page);
        $rows = new Collection($paginator->items());
        $items = $this->items($provider, $rows, $can);
        $result = Paginated::make($paginator, fn () => []);

        return ['query' => $term, 'type' => $type, 'items' => $items, 'pagination' => $result['pagination']];
    }

    /** @return array<int, array<string, mixed>> */
    private function items(SearchProvider $provider, Collection $rows, Capabilities $can): array
    {
        $provider->prepare($rows, $can);

        return $rows->map(fn ($row) => $provider->item($row, $can))->values()->all();
    }
}

<?php

namespace App\Services\Search;

use App\Services\Preferences\Capabilities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * One kind of universal search result (Phase 15, D5). A provider queries only through the access
 * service of its module (the same scope as the module's own list) and returns only fields that
 * list already shows, plus a `link` of a type and uuids (like NotificationLink).
 */
interface SearchProvider
{
    /** The result type ("cases", "clients", …). */
    public function type(): string;

    /** @return array<int, string> roles that have this type (Capabilities::ADVOCATE / CLIENT) */
    public function roles(): array;

    /** Whether the person can use the module right now (feature switch, practice, permission). */
    public function available(Capabilities $can): bool;

    /** Matching rows in the person's scope, ordered, with what item() needs eager-loaded. */
    public function query(Capabilities $can, string $term): Builder;

    /** Loads what the items of one page need in bulk (no query per row). */
    public function prepare(Collection $rows, Capabilities $can): void;

    /** @return array{type: string, uuid: string, title: string, subtitle: string|null, meta: array<string, mixed>, link: array<string, string>} */
    public function item(Model $row, Capabilities $can): array;
}

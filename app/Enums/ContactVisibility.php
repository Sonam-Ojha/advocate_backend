<?php

namespace App\Enums;

/** Who may see a contact detail of a network profile (Phase 13). Never the public internet: readers are signed-in advocates. */
enum ContactVisibility: string
{
    case Hidden = 'hidden';
    case Connections = 'connections';
    case Network = 'network';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

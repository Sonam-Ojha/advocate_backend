<?php

namespace App\Enums;

/** Upgrade proration (Phase 17 D7): no credit, or the unused part of the current paid period as a credit. */
enum ProrationPolicy: string
{
    case None = 'none';
    case CreditUnused = 'credit_unused';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

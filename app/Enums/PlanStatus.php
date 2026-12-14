<?php

namespace App\Enums;

/** Lifecycle of a subscription plan (Phase 17 D2); `is_active` mirrors `active` for older code. */
enum PlanStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';
    case Archived = 'archived';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

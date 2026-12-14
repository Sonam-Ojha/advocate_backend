<?php

namespace App\Enums;

/** Whether an advocate is taking new work (Phase 13, shown on the network profile). */
enum AdvocateAvailability: string
{
    case Available = 'available';
    case Limited = 'limited';
    case Unavailable = 'unavailable';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

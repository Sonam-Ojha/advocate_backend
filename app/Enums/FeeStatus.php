<?php

namespace App\Enums;

/** Document state of a client fee (Phase 13). Whether it is paid is computed: App\Enums\FeePaymentStatus. */
enum FeeStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Cancelled = 'cancelled';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

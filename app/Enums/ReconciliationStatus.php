<?php

namespace App\Enums;

/** Result of comparing a payment with the gateway's own record (Phase 17 D8, PaymentReconciliation). */
enum ReconciliationStatus: string
{
    case Unchecked = 'unchecked';
    case Matched = 'matched';
    case Mismatch = 'mismatch';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}

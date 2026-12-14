<?php

namespace App\Enums;

/** A payment dispute / chargeback (Phase 17 §15), from a gateway webhook or recorded by an admin. */
enum DisputeStatus: string
{
    case Open = 'open';
    case UnderReview = 'under_review';
    case Won = 'won';
    case Lost = 'lost';
    case Closed = 'closed';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }

    public function isResolved(): bool
    {
        return in_array($this, [self::Won, self::Lost, self::Closed], true);
    }
}

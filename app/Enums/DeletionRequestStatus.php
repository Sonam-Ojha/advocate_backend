<?php

namespace App\Enums;

/** An account deletion request (Phase 16). Approval deactivates the account; no data is erased. */
enum DeletionRequestStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Declined = 'declined';
    case Cancelled = 'cancelled';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

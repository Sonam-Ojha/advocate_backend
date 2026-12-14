<?php

namespace App\Enums;

/** State of a case referral (Phase 13). */
enum ReferralStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Completed = 'completed';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    /** Still waiting for an answer or being worked on: a second copy is refused. */
    public function isOpen(): bool
    {
        return $this === self::Pending || $this === self::Accepted;
    }
}

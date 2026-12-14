<?php

namespace App\Enums;

/** An advocate verification request (Phase 16, D6). Open = submitted or needs_info; the review is manual. */
enum VerificationRequestStatus: string
{
    case Submitted = 'submitted';
    case NeedsInfo = 'needs_info';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return $this === self::Submitted || $this === self::NeedsInfo;
    }

    /** @return list<string> */
    public static function open(): array
    {
        return [self::Submitted->value, self::NeedsInfo->value];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

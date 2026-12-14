<?php

namespace App\Enums;

/** Audit trail entries of a case referral (Phase 13). Stored as {type, properties}, never as text. */
enum ReferralEventType: string
{
    case Created = 'created';
    case FileAdded = 'file_added';
    case FileRemoved = 'file_removed';
    case Viewed = 'viewed';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Completed = 'completed';
    case FileDownloaded = 'file_downloaded';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

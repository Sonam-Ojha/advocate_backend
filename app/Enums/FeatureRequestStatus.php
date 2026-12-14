<?php

namespace App\Enums;

/** A feature board item (Phase 18, D7). Votes are taken while open, planned or in progress; merged items are hidden. */
enum FeatureRequestStatus: string
{
    case Open = 'open';
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Released = 'released';
    case Declined = 'declined';
    case Merged = 'merged';

    public function votable(): bool
    {
        return in_array($this, [self::Open, self::Planned, self::InProgress], true);
    }

    /** Shown to advocates and clients. */
    public function visible(): bool
    {
        return $this !== self::Merged && $this !== self::Declined;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

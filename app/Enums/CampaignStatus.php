<?php

namespace App\Enums;

/** A notification campaign (Phase 18, D9): draft → scheduled → sending → sent; draft or scheduled → cancelled. */
enum CampaignStatus: string
{
    case Draft = 'draft';
    case Scheduled = 'scheduled';
    case Sending = 'sending';
    case Sent = 'sent';
    case Cancelled = 'cancelled';

    public function editable(): bool
    {
        return $this === self::Draft || $this === self::Scheduled;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

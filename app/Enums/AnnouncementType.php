<?php

namespace App\Enums;

/** Kind of platform announcement (Phase 16, group C). Labels: lang announcements.types.<value>. */
enum AnnouncementType: string
{
    case General = 'general';
    case Feature = 'feature';
    case Maintenance = 'maintenance';
    case Policy = 'policy';
    case Security = 'security';
    case Event = 'event';
    /** Phase 18: an offer or campaign from the platform team (shown like any announcement; never a payment link in the apps). */
    case Promotion = 'promotion';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

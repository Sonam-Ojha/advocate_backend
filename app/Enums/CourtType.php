<?php

namespace App\Enums;

enum CourtType: string
{
    case SupremeCourt = 'supreme_court';
    case HighCourt = 'high_court';
    case DistrictCourt = 'district_court';
    case Tribunal = 'tribunal';
    case ConsumerForum = 'consumer_forum';
    case Other = 'other';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

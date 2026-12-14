<?php

namespace App\Enums;

/** How often a scheduled report runs (Phase 17, D18). `custom` = chosen days of the week and / or of the month. */
enum ReportFrequency: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Custom = 'custom';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }
}

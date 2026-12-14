<?php

namespace App\Enums;

/** The window an AI usage adjustment raises (Phase 16): today's or this month's limits. */
enum AiAdjustmentPeriod: string
{
    case Day = 'day';
    case Month = 'month';
}

<?php

namespace App\Enums;

/** How often a subscription plan is billed (Phase 11). */
enum BillingCycle: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case HalfYearly = 'half_yearly';
    case Yearly = 'yearly';
    /** Phase 17 D2: a custom period (`duration_unit` days, or months that match no standard cycle). */
    case Custom = 'custom';

    /** Usual length of one period; a plan may set its own `duration_months`. */
    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Quarterly => 3,
            self::HalfYearly => 6,
            self::Yearly => 12,
            self::Custom => 1,
        };
    }
}

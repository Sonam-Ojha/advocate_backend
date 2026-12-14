<?php

namespace App\Enums;

/** How the current subscription period started (Phase 11). */
enum SubscriptionSource: string
{
    case Trial = 'trial';
    case Payment = 'payment';
    /** Activated or extended by the Super Admin without an online payment. */
    case Manual = 'manual';
    /** Phase 17 D2: a free plan (price 0) taken without a payment. */
    case Free = 'free';
}

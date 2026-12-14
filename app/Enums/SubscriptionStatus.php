<?php

namespace App\Enums;

/**
 * Stored state of a subscription row (Phase 11; Phase 17 D7 lifecycle). Change it only through
 * App\Services\Billing\SubscriptionLifecycle::transition() (explicit allowed-transition table, one
 * `subscription_events` row per change). What it means today is App\Enums\AccessStatus.
 */
enum SubscriptionStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    /** A purchase was started for an account without a running period; waiting for the payment result (group B). */
    case PendingPayment = 'pending_payment';
    /** The paid period ended; full access continues for the grace days. */
    case Grace = 'grace';
    case Expired = 'expired';
    /** Cancelled by the advocate (or an admin) and the period has ended. */
    case Cancelled = 'cancelled';
    /** Suspended by a Super Admin: read-only until unsuspended. */
    case Suspended = 'suspended';
    /** The period's payment was refunded (group B): read-only until a new purchase. */
    case Refunded = 'refunded';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}

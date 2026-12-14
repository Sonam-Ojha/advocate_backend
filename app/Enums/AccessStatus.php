<?php

namespace App\Enums;

/**
 * Where an advocate stands right now (Phase 11; Phase 17 adds free_launch, suspended, cancelled, refunded and
 * pending_payment). Never stored: computed by App\Services\Billing\SubscriptionAccess from the subscription row, the
 * complimentary access rows and the billing settings.
 */
enum AccessStatus: string
{
    /** Free access given by the Super Admin (lifetime or until a date). */
    case Complimentary = 'complimentary';
    /** Phase 17: the platform's free launch mode (no payment needed). */
    case FreeLaunch = 'free_launch';
    case Trial = 'trial';
    case Active = 'active';
    /** The paid period ended; full access continues for the grace days. */
    case Grace = 'grace';
    /** Trial or paid period (and grace) ended. */
    case Expired = 'expired';
    /** Phase 17: cancelled and the period has ended. */
    case Cancelled = 'cancelled';
    /** Phase 17: suspended by a Super Admin. */
    case Suspended = 'suspended';
    /** Phase 17: the period's payment was refunded. */
    case Refunded = 'refunded';
    /** Phase 17: a first purchase is waiting for its payment result. */
    case PendingPayment = 'pending_payment';
    /** Never had a subscription or trial. */
    case None = 'none';

    /** Full access while subscriptions are enforced? */
    public function grantsAccess(): bool
    {
        return in_array($this, [self::Complimentary, self::FreeLaunch, self::Trial, self::Active, self::Grace], true);
    }
}

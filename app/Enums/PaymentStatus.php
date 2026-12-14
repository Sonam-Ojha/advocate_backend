<?php

namespace App\Enums;

/**
 * Payment state (Phase 11; Phase 17 D8). Only a verified gateway webhook or a server-side status check
 * (PaymentWebhooks, PaymentReconciliation) moves a payment to paid or failed; the advocate may cancel an unpaid one;
 * refunds move a paid one to refunded / partially_refunded (PaymentRefunds, from the provider's answer only).
 */
enum PaymentStatus: string
{
    case Created = 'created';
    /** The gateway reports the attempt is in progress (status check); still unpaid. */
    case Pending = 'pending';
    case Paid = 'paid';
    case Failed = 'failed';
    /** Cancelled by the advocate before it was paid. */
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
    case PartiallyRefunded = 'partially_refunded';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }

    /** Not paid yet and still able to be paid / cancelled. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Created, self::Pending], true);
    }

    /** Money was received (refunds may have followed). */
    public function wasPaid(): bool
    {
        return in_array($this, [self::Paid, self::Refunded, self::PartiallyRefunded], true);
    }

    /** @return list<string> statuses that count as money received */
    public static function paidValues(): array
    {
        return [self::Paid->value, self::Refunded->value, self::PartiallyRefunded->value];
    }
}

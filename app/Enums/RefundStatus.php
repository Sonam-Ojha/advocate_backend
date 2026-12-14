<?php

namespace App\Enums;

/**
 * Refund state (Phase 17 D8): requested (recorded, not yet at the provider) → pending (accepted by the provider) →
 * succeeded | failed, only from the provider's answer or a verified webhook.
 */
enum RefundStatus: string
{
    case Requested = 'requested';
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }

    /** Counts against the refundable amount (not failed). */
    public function holdsAmount(): bool
    {
        return $this !== self::Failed;
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed], true);
    }
}

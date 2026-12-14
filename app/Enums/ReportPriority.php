<?php

namespace App\Enums;

/**
 * How urgently a report should be looked at (Phase 16). Derived from the reason until a moderator sets it:
 * a report about confidential client details is the most urgent, spam the least.
 */
enum ReportPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Urgent = 'urgent';

    public static function forReason(ReportReason $reason): self
    {
        return match ($reason) {
            ReportReason::Confidential => self::Urgent,
            ReportReason::Harassment => self::High,
            ReportReason::Spam => self::Low,
            default => self::Normal,
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Urgent => 4,
            self::High => 3,
            self::Normal => 2,
            self::Low => 1,
        };
    }

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

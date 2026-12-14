<?php

namespace App\Enums;

/** State of a support ticket (Phase 16, group C). Labels: lang support.statuses.<value>. */
enum SupportTicketStatus: string
{
    case Open = 'open';
    case Assigned = 'assigned';
    case InProgress = 'in_progress';
    case WaitingForUser = 'waiting_for_user';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function isFinished(): bool
    {
        return $this === self::Resolved || $this === self::Closed;
    }

    /** @return list<self> */
    public static function unfinished(): array
    {
        return [self::Open, self::Assigned, self::InProgress, self::WaitingForUser];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

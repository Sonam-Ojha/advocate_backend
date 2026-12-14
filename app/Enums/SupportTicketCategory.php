<?php

namespace App\Enums;

/** What a support ticket is about (Phase 16, group C). Labels: lang support.categories.<value>. */
enum SupportTicketCategory: string
{
    case Account = 'account';
    case Billing = 'billing';
    case Technical = 'technical';
    case Verification = 'verification';
    case Ai = 'ai';
    case Courts = 'courts';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

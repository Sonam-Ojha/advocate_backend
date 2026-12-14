<?php

namespace App\Enums;

/** Area of the product a feedback item is about (Phase 16, group C). Labels: lang feedback.categories.<value>. */
enum FeedbackCategory: string
{
    case General = 'general';
    case Cases = 'cases';
    case Documents = 'documents';
    case Hearings = 'hearings';
    case Ai = 'ai';
    case Courts = 'courts';
    case Billing = 'billing';
    case Messaging = 'messaging';
    case Community = 'community';
    case Network = 'network';
    case MobileApp = 'mobile_app';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

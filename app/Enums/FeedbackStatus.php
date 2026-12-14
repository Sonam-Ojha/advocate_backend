<?php

namespace App\Enums;

/** Where a feedback item stands (Phase 16, group C). Labels: lang feedback.statuses.<value>. */
enum FeedbackStatus: string
{
    case New = 'new';
    case UnderReview = 'under_review';
    case Planned = 'planned';
    case InDevelopment = 'in_development';
    case Completed = 'completed';
    case Rejected = 'rejected';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

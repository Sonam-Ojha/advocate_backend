<?php

namespace App\Enums;

/** Kind of feedback (Phase 16, group C). Labels: lang feedback.types.<value>. */
enum FeedbackType: string
{
    case Bug = 'bug';
    case FeatureRequest = 'feature_request';
    case Improvement = 'improvement';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

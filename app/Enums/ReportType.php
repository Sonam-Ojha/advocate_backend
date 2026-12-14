<?php

namespace App\Enums;

/**
 * Scheduled business report types (Phase 17, D18; docs/SCHEDULED_REPORTS.md). Each type needs `reports.view` plus its module
 * permission, for the person who creates the schedule, for every recipient at delivery time and for downloads.
 */
enum ReportType: string
{
    case Revenue = 'revenue';
    case Subscriptions = 'subscriptions';
    case UserGrowth = 'user_growth';
    case PaymentFailures = 'payment_failures';
    case UpcomingExpiries = 'upcoming_expiries';
    case AiUsage = 'ai_usage';
    case Referrals = 'referrals';
    case Expenses = 'expenses';
    case FeatureUsage = 'feature_usage';

    /** The module permission the report's data needs (on top of reports.view). */
    public function permission(): AdminPermission
    {
        return match ($this) {
            self::Revenue, self::Subscriptions, self::UserGrowth, self::AiUsage, self::FeatureUsage => AdminPermission::AnalyticsView,
            self::PaymentFailures => AdminPermission::PaymentsView,
            self::UpcomingExpiries => AdminPermission::SubscriptionsView,
            self::Referrals => AdminPermission::ReferralsView,
            self::Expenses => AdminPermission::ExpensesView,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $t) => $t->value, self::cases());
    }
}

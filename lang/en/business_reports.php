<?php

// Phase 17 group D2: revenue dashboard, subscription metrics and scheduled business reports (docs/SCHEDULED_REPORTS.md).
return [
    'types' => [
        'revenue' => 'Revenue',
        'subscriptions' => 'Subscription metrics',
        'user_growth' => 'User growth',
        'payment_failures' => 'Payment failures',
        'upcoming_expiries' => 'Upcoming expiries',
        'ai_usage' => 'AI usage and cost',
        'referrals' => 'Referral performance',
        'expenses' => 'Business expenses',
        'feature_usage' => 'Feature usage',
    ],
    'frequencies' => [
        'daily' => 'Daily',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'custom' => 'Custom days',
    ],
    'formats' => [
        'csv' => 'CSV',
        'pdf' => 'PDF',
    ],
    'channels' => [
        'in_app' => 'In the console',
        'email' => 'In the console and by email',
    ],
    'run_statuses' => [
        'queued' => 'Queued',
        'running' => 'Generating',
        'completed' => 'Ready',
        'failed' => 'Failed',
        'unavailable' => 'Data source not available',
    ],
    'reasons' => [
        'source_not_built' => 'The data for this report is not available yet.',
        'generation_failed' => 'The report could not be generated. Try running it again.',
        'no_paid_subscribers_at_start' => 'There were no paid subscribers at the start of the period.',
        'no_paid_subscribers' => 'There are no paid subscribers.',
        'no_advocates' => 'No advocates are registered.',
        'less_than_3_months_history' => 'Less than three months of payment history.',
        'no_churn_observed' => 'No churn was observed in the period, so lifetime value cannot be estimated.',
        'no_trials_started' => 'No trials started in the period.',
        'no_registrations' => 'No advocates registered in the period.',
    ],
    'labels' => [
        'test_data' => 'Test / sandbox payments (not revenue)',
        'estimated' => 'Estimated',
        'insufficient_data' => 'Not enough data',
    ],
    'errors' => [
        'archived' => 'This report schedule is archived.',
        'permission_not_held' => 'You do not have access to the data of this report.',
        'recipients_not_allowed' => 'Every recipient must be an active admin with access to this report.',
        'unknown_metrics' => 'Unknown columns for this report: :metrics.',
        'custom_needs_days' => 'Choose at least one weekday or day of the month.',
        'monthly_one_day' => 'A monthly report runs on one day of the month.',
        'run_exists' => 'This period has already been generated.',
        'file_not_ready' => 'The report file is not ready.',
        'future_period' => 'The period cannot end in the future.',
        'period_too_long' => 'The period can be at most :days days.',
    ],
];

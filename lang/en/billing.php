<?php

// Subscriptions, complimentary access and payments (Phase 11) — API messages.
return [
    'checkout_started' => 'Payment started.',
    'settings_saved' => 'Billing settings saved.',
    'plan_saved' => 'Plan saved.',
    'plan_activated' => 'Plan activated.',
    'plan_deactivated' => 'Plan deactivated. Current subscribers keep it until their period ends.',
    'subscription_activated' => 'Subscription activated.',
    'subscription_extended' => 'Subscription extended.',
    'complimentary_granted' => 'Complimentary access granted.',
    'complimentary_extended' => 'Complimentary access extended.',
    'complimentary_changed' => 'Complimentary access updated.',
    'complimentary_reactivated' => 'Complimentary access reactivated.',
    'complimentary_revoked' => 'Complimentary access revoked.',

    'errors' => [
        'subscription_read_only' => 'Your account is in read-only mode. You can view and export your data; renew your subscription to add or change records.',
        'feature_not_in_plan' => 'Your current plan does not include this feature. Upgrade your plan to use it.',
        'plan_limit_reached' => 'You have reached the limit of your current plan. Upgrade your plan to add more.',
        'payments_unavailable' => 'Online payment is not available right now. Please contact support to activate your subscription.',
        'plan_unavailable' => 'This plan is no longer available.',
        'complimentary_lifetime' => 'Your account has lifetime complimentary access. No payment is needed.',
        'invalid_signature' => 'The request could not be verified.',
        'no_subscription' => 'This advocate has no subscription to extend. Activate a plan first.',
        'complimentary_exists' => 'This advocate already has complimentary access. Change its expiry or revoke it instead.',
        'no_complimentary' => 'This advocate has no complimentary access right now.',
        'system_entitlement' => 'This is a system entitlement set on the server. It cannot be changed from the console.',
        'date_in_past' => 'Choose today or a later date.',
        'date_not_later' => 'Choose a date later than the current one.',
        'nothing_to_change' => 'This is what the advocate already has. Choose something different.',
        'not_revoked' => 'Only revoked access can be reactivated.',
    ],
    // Field names used in validation messages of the plan form.
    'attributes' => [
        'name_hi' => 'Hindi name',
        'description_hi' => 'Hindi description',
        'billing_cycle' => 'billing cycle',
        'duration_months' => 'duration',
        'price_minor' => 'price',
        'discount_percent' => 'discount',
        'sort_order' => 'position',
        'code' => 'code',
        'features' => 'features',
        'limits' => 'limits',
    ],
];

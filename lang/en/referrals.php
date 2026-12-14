<?php

// Phase 17 group C: platform growth referrals and non-cash rewards (docs/REFERRAL_AND_REWARDS.md). Keys must match lang/hi/referrals.php.
return [
    'messages' => [
        'settings_saved' => 'Referral program settings saved.',
        'campaign_saved' => 'Referral campaign saved.',
        'reward_revoked' => 'Reward revoked.',
    ],
    'errors' => [
        'value_required' => 'Enter a reward value greater than zero.',
        'percent_range' => 'A percentage discount must be between 1 and 100.',
        'feature_key' => 'Choose a feature that can be switched on per user.',
        'campaign_dates' => 'The campaign must end after it starts.',
        'range_too_long' => 'The date range is too long.',
        'reward_not_revocable' => 'Only a pending or granted reward can be revoked.',
    ],
    'statuses' => [
        'registered' => 'Registered',
        'qualified' => 'Qualified',
        'rewarded' => 'Rewarded',
        'rejected' => 'Not eligible',
    ],
    'reward_types' => [
        'discount_coupon' => 'Subscription discount coupon',
        'extra_days' => 'Extra subscription days',
        'extra_ai' => 'Extra AI requests',
        'feature_access' => 'Feature access',
    ],
    'reward_statuses' => [
        'pending' => 'Pending',
        'granted' => 'Granted',
        'expired' => 'Expired',
        'revoked' => 'Revoked',
    ],
    'qualification_rules' => [
        'verified_phone_and_cases' => 'Verified mobile number and cases created',
        'first_payment' => 'First paid subscription payment',
    ],
    'rejection_reasons' => [
        'self_referral' => 'Own account',
        'same_phone' => 'Same mobile number as the referrer',
        'same_email' => 'Same email as the referrer',
        'phone_already_referred' => 'Mobile number already referred',
        'phone_used_before' => 'Mobile number used by an older account',
        'role_not_eligible' => 'Account type not eligible',
        'referrer_limit' => 'Referrer reward limit reached',
        'campaign_limit' => 'Campaign reward limit reached',
    ],
    'pending_reasons' => [
        'no_subscription' => 'Applied once the advocate has a subscription or trial',
        'subscription_not_extendable' => 'The subscription cannot be extended in its current state',
        'feature_unavailable' => 'The feature cannot be switched on per user',
        'feature_override_exists' => 'An admin setting already controls this feature for the account',
        'coupon_service_unavailable' => 'Coupons cannot be issued yet',
    ],
];

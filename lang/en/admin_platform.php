<?php

// Phase 16, group B: feature control, complimentary access list, AI management (docs/FEATURE_CONTROL.md,
// docs/COMPLIMENTARY_ACCESS.md, docs/AI_MANAGEMENT.md). Keep the keys identical in lang/hi/admin_platform.php.
return [
    'verification_required' => 'This feature is available once your advocate profile is verified.',

    'features' => [
        'names' => [
            'case_management' => 'Case management',
            'hearings_calendar' => 'Hearings calendar',
            'tasks' => 'Tasks',
            'chambers' => 'Chambers',
            'client_portal' => 'Client portal',
            'documents' => 'Documents',
            'billing' => 'Client fees and finance',
            'network' => 'Advocate network and referrals',
            'ai_assistant' => 'Legal AI assistant',
            'subscriptions' => 'Subscriptions',
            'court_tracker' => 'Court tracker',
            'messaging' => 'Chat',
            'community' => 'Advocate community',
        ],
        'saved' => 'Feature setting saved.',
        'override_saved' => 'Override saved.',
        'override_removed' => 'Override removed.',
        'not_controllable' => 'This feature cannot be switched from the console yet: the server does not check it.',
        'target_invalid' => 'Choose an advocate or client account, the advocate or client role, or a subscription plan.',
        'nothing_to_change' => 'Send a new state or the verification requirement.',
    ],

    'ai' => [
        'busy' => 'Another AI request of yours is being checked. Please try again in a moment.',
        'complimentary_limits_saved' => 'AI limits for complimentary access saved.',
        'adjustment_saved' => 'Extra AI usage added.',
        'adjustment_cancelled' => 'Extra AI usage withdrawn.',
        'adjustment_empty' => 'Add extra requests, extra tokens or both.',
        'endpoint_refused' => [
            'scheme' => 'The address must start with http:// or https://.',
            'credentials' => 'The address must not contain a user name or password.',
            'invalid_host' => 'The address has no valid host name.',
            'private' => 'Private, local, link-local and cloud metadata addresses are not allowed (only the configured local Ollama address is).',
        ],
    ],
];

<?php

// Phase 19 (docs/PHASE_19_PLAN.md D1–D4): sessions and security alerts. Keys must match lang/hi/security.php.
return [
    'errors' => [
        'not_yourself' => 'You cannot do this for your own account.',
        'owner_protected' => 'The Owner Admin cannot be changed by another admin.',
        'session_ended' => 'This session was ended. Please sign in again.',
        'session_not_found' => 'Session not found.',
        'alert_not_found' => 'Alert not found.',
        'alert_not_open' => 'Only an open alert can be acknowledged.',
        'alert_resolved' => 'This alert is already resolved.',
        'person_not_found' => 'Account not found.',
        'target_is_admin' => 'Sessions of admin accounts are managed in the admin sessions overview.',
    ],
    'messages' => [
        'session_ended' => 'Session ended.',
        'alert_acknowledged' => 'Alert acknowledged.',
        'alert_resolved' => 'Alert resolved.',
    ],
];

<?php

// Phase 19 (docs/PHASE_19_PLAN.md D1–D4): two-factor, sessions and security alerts. Keys must match lang/hi/security.php.
return [
    'errors' => [
        'two_factor_setup_required' => 'Set up two-factor authentication to open the admin console.',
        'two_factor_required' => 'Enter the code from your authenticator app to open the admin console.',
        'two_factor_locked' => 'Too many wrong codes in a row. Sign in with one of your recovery codes, or ask the Owner Admin to reset your two-factor.',
        'two_factor_invalid_code' => 'That code is not valid. Check the time on your device and try the newest code.',
        'two_factor_already_enabled' => 'Two-factor authentication is already on for this account.',
        'two_factor_setup_missing' => 'Start the two-factor setup first.',
        'owner_only' => 'Only the Owner Admin can do this.',
        'not_yourself' => 'You cannot do this for your own account.',
        'owner_protected' => 'The Owner Admin cannot be changed by another admin.',
        'admin_not_found' => 'Admin not found.',
        'session_ended' => 'This session was ended. Please sign in again.',
        'session_not_found' => 'Session not found.',
        'alert_not_found' => 'Alert not found.',
        'alert_not_open' => 'Only an open alert can be acknowledged.',
        'alert_resolved' => 'This alert is already resolved.',
        'person_not_found' => 'Account not found.',
        'target_is_admin' => 'Sessions of admin accounts are managed in the admin sessions overview.',
    ],
    'messages' => [
        'two_factor_next' => 'Password accepted. Complete two-factor authentication to continue.',
        'two_factor_enabled' => 'Two-factor authentication is on. Keep your recovery codes somewhere safe.',
        'recovery_codes_regenerated' => 'New recovery codes created. The old codes no longer work.',
        'two_factor_reset' => 'Two-factor authentication was reset. The admin sets it up again at their next sign-in.',
        'session_ended' => 'Session ended.',
        'alert_acknowledged' => 'Alert acknowledged.',
        'alert_resolved' => 'Alert resolved.',
    ],
];

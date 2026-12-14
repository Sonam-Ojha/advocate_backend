<?php

// Phase 18: integration management (keys identical in en and hi).
return [
    'saved' => 'Integration settings saved.',
    'errors' => [
        'unknown_provider' => 'Unknown provider.',
        'driver_missing' => 'This provider has no driver yet. Its credentials can be stored, but it cannot be selected.',
        'no_switch' => 'This integration has no on/off switch; choose a provider instead.',
        'unknown_field' => 'Unknown field.',
        'unknown_category' => 'Unknown integration.',
        'nothing_to_change' => 'Send a new state or provider.',
    ],
    'checks' => [
        'ok' => 'Configuration complete. No test message was sent.',
        'disabled' => 'The channel is switched off.',
        'provider_not_selected' => 'No provider is selected.',
        'driver_missing' => 'The selected provider has no driver yet.',
        'credentials_missing' => 'Required fields are missing.',
        'not_available_here' => 'The provider is configured but not available in this environment.',
        'development_only' => 'The development adapter is selected: nothing is delivered.',
        'log_driver_in_production' => 'The development adapter is selected in production: nothing is delivered.',
    ],
];

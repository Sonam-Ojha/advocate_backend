<?php

// Phase 19 group B2: system operations (health, backups, errors, storage, rate and upload limits). Console messages (the console is
// English only; the Hindi file keeps the same keys for parity).
return [
    'health_run' => 'Health checks finished.',
    'backup_requested' => 'Backup started. It appears in the list when it finishes.',
    'backup_verified' => 'Backup verified: the file is present and intact.',
    'backup_verify_failed' => 'The backup did not pass verification.',
    'error_status_saved' => 'Error status saved.',
    'storage_scanned' => 'Storage scan finished. Nothing was deleted.',
    'settings_saved' => 'Settings saved.',
    'errors' => [
        'backup_in_progress' => 'A backup is already running. Try again when it finishes.',
        'backup_not_verifiable' => 'Only a successful backup can be verified.',
    ],
];

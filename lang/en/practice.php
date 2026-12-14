<?php

// Client and case management (Phase 05). Keep keys identical in lang/hi/practice.php (tested).
return [
    'no_practice' => 'Your account is not part of an active practice.',

    'client_created' => 'Client added.',
    'client_updated' => 'Client updated.',
    'client_archived_done' => 'Client archived.',
    'client_restored' => 'Client restored.',
    'client_archived' => 'This client is archived. Restore the client to make changes.',
    'client_already_linked' => 'This client is already connected to a client account.',
    'client_contact_required' => 'Add a mobile number or email address for this client before sending an invitation.',

    'case_created' => 'Case created.',
    'case_updated' => 'Case updated.',
    'case_archived_done' => 'Case archived.',
    'case_restored' => 'Case restored.',
    'case_archived' => 'This case is archived. Restore the case to make changes.',

    'note_created' => 'Note added.',
    'note_updated' => 'Note updated.',
    'note_deleted' => 'Note deleted.',
    'note_not_author' => 'Only the author of a note can change it.',
    'event_created' => 'Timeline event added.',

    'invitation_created' => 'Invitation link created.',
    'invitation_revoked_done' => 'Invitation link revoked.',
    'invitation_invalid' => 'This invitation link is not valid.',
    'invitation_expired' => 'This invitation link has expired. Ask your advocate for a new one.',
    'invitation_revoked' => 'This invitation link is no longer active. Ask your advocate for a new one.',
    'invitation_accepted' => 'Invitation accepted. Your cases are now in your account.',
    'invitation_mismatch' => 'This invitation was sent to a different mobile number or email address. Sign in with the account the invitation was sent to.',
    'invitation_used' => 'This invitation link has already been used. Sign in with the account that accepted it, or ask your advocate for a new one.',
    'invitation_register_mismatch' => 'This invitation was sent to a different mobile number or email address. Register with the mobile number or email address the invitation was sent to.',
    'invitation_email_unverified' => 'Verify your email address first: the invitation was sent to it. Then accept the invitation.',

    'invitation_mail' => [
        'subject' => ':advocate invited you to :app',
        'greeting' => 'Hello :client,',
        'intro' => ':advocate (:practice) invited you to follow your cases, hearing dates and updates in the :app mobile app.',
        'action' => 'Open the invitation',
        'expiry' => 'This link works until :date. Install the mobile app, then accept it there (More → Accept an invitation) or paste it when you register. Use this email address or the mobile number your advocate has.',
        'ignore' => 'If you were not expecting this, you can ignore this email.',
    ],

    'validation' => [
        'phone' => 'Enter a valid mobile number.',
        'pincode' => 'Enter a 6-digit PIN code.',
        'cnr_format' => 'A CNR number has 16 characters: 4 letters followed by 12 digits (for example DLHC010012342024).',
        'cnr_unique' => 'Another case in your practice already has this CNR number.',
        'client_required' => 'Select at least one client.',
        'client_unknown' => 'This client was not found in your practice.',
        'client_archived' => 'This client is archived and cannot be added to a case.',
    ],
];

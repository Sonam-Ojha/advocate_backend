<?php

// Phase 16 group A: advocates, verification, clients and deletion requests (lang/hi/admin_people.php keeps identical keys).
return [
    'validation' => [
        'file_invalid' => 'The file could not be uploaded. Please try again.',
        'file_type' => 'Upload a PDF or an image (:types).',
        'file_size' => 'Each file must be smaller than :mb MB.',
        'file_content' => 'The file does not match its type. Upload the original PDF or image.',
    ],
    'errors' => [
        'not_found' => 'This account was not found.',
        'target_is_admin' => 'This account has admin access. Manage it in the admins section.',
        'not_active' => 'Only an active account can be suspended.',
        'already_active' => 'This account is already active.',
        'moderation_suspension' => 'This account has a moderation suspension. Lift it in the moderation section.',
        'already_verified' => 'Your enrollment is already verified.',
        'verification_open' => 'You already have a verification request under review.',
        'not_awaiting_info' => 'Documents can be added only when the reviewer has asked for them.',
        'too_many_documents' => 'A request can have at most :max documents.',
        'verification_closed' => 'This verification request is already closed.',
        'not_yourself' => 'You cannot review your own verification.',
        'not_verified' => 'This advocate is not verified.',
        'no_open_request' => 'You have no verification request under review.',
        'deletion_admin' => 'This account cannot request deletion here. Contact the platform team.',
    ],
    'messages' => [
        'suspended' => 'Account suspended. It has been signed out everywhere.',
        'restored' => 'Account restored.',
        'sessions_revoked' => 'The account has been signed out everywhere.',
        'note_added' => 'Note added.',
        'bulk_done' => ':done of :total accounts updated.',
        'restricted' => 'Restriction added.',
        'verification_approved' => 'Verification approved.',
        'verification_rejected' => 'Verification rejected.',
        'verification_info_requested' => 'The advocate has been asked for more documents.',
        'reverification_required' => 'The advocate must verify again.',
        'verification_submitted' => 'Your verification request has been sent. The platform team checks it by hand.',
        'verification_resubmitted' => 'Documents added. Your request is back with the reviewer.',
        'verification_cancelled' => 'Verification request cancelled.',
        'deletion_requested' => 'Your account is closed and you are signed out. Your records are kept; contact support about your data.',
    ],
];

<?php

// Advocate network and case referrals (Phase 13). Keep the keys identical to lang/hi/network.php.
return [
    'profile_saved' => 'Your network profile was saved.',
    'photo_saved' => 'Your profile photo was saved.',
    'photo_removed' => 'Your profile photo was removed.',
    'request_sent' => 'Connection request sent.',
    'request_accepted' => 'You are now connected.',
    'request_rejected' => 'Connection request declined.',
    'connection_ended' => 'The connection was removed.',
    'referral_sent' => 'The referral was sent.',
    'referral_accepted' => 'You accepted the referral.',
    'referral_rejected' => 'You declined the referral.',
    'referral_withdrawn' => 'The referral was withdrawn.',
    'referral_completed' => 'The referral was marked as completed.',
    'file_added' => 'The document was attached.',
    'file_removed' => 'The document was removed.',

    'errors' => [
        'connect_self' => 'You cannot connect with yourself.',
        'request_limit' => 'You can send up to :count connection requests a day. Please try again tomorrow.',
        'already_connected' => 'You are already connected with this advocate.',
        'request_waiting' => 'This advocate has already sent you a request. Open your requests to answer it.',
        'request_cooldown' => 'This advocate declined your earlier request. You can ask again after :days days.',
        'connection_not_open' => 'This request has already been answered or withdrawn.',
        'refer_self' => 'You cannot refer a case to yourself.',
        'consent_required' => 'Confirm that your client has agreed to share this information before you send the referral.',
        'referral_limit' => 'You can send up to :count referrals a day. Please try again tomorrow.',
        'documents_need_case' => 'Choose the case first: documents can be attached only from the case you are referring.',
        'too_many_files' => 'A referral can carry up to :count documents.',
        'referral_duplicate' => 'You have already referred this matter to this advocate and it is still open.',
        'referral_not_pending' => 'This referral has already been answered or withdrawn.',
        'referral_not_open' => 'This referral is closed and can no longer be changed.',
        'document_unavailable' => 'One of the documents could not be found in this case.',
        'document_restricted' => 'A restricted document cannot be attached to a referral.',
        'profile_incomplete' => 'Add your city, state and at least one practice area before you list your profile.',
    ],
];

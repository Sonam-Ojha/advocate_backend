<?php

// Phase 16 group C: support tickets (lang/hi/support.php keeps identical keys).
return [
    'categories' => [
        'account' => 'Account and sign-in',
        'billing' => 'Subscription and payments',
        'technical' => 'Technical problem',
        'verification' => 'Advocate verification',
        'ai' => 'Legal AI',
        'courts' => 'Court tracker',
        'other' => 'Something else',
    ],
    'statuses' => [
        'open' => 'Open',
        'assigned' => 'Assigned',
        'in_progress' => 'In progress',
        'waiting_for_user' => 'Waiting for your reply',
        'resolved' => 'Resolved',
        'closed' => 'Closed',
    ],
    'priorities' => [
        'low' => 'Low',
        'normal' => 'Normal',
        'high' => 'High',
        'urgent' => 'Urgent',
    ],
    'messages' => [
        'created' => 'Your ticket has been created. Our team will reply here.',
        'replied' => 'Reply sent.',
        'reopened' => 'Ticket reopened.',
        'rated' => 'Thank you for your rating.',
        'note_added' => 'Internal note added.',
        'assigned' => 'Assignment updated.',
        'updated' => 'Ticket updated.',
    ],
    'errors' => [
        'finished' => 'This ticket is resolved or closed. Reopen it to reply.',
        'not_finished' => 'This ticket is still open.',
        'reopen_expired' => 'A ticket can be reopened only within :days days of its resolution. Please create a new ticket.',
        'already_rated' => 'You have already rated this ticket.',
        'assignee_invalid' => 'Choose an active admin who can work on support tickets.',
        'range_too_long' => 'Choose a period of at most one year.',
    ],
];

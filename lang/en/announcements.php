<?php

// Phase 16 group C: announcements (lang/hi/announcements.php keeps identical keys).
return [
    'types' => [
        'general' => 'General',
        'feature' => 'New feature',
        'maintenance' => 'Maintenance',
        'policy' => 'Policy update',
        'security' => 'Security',
        'event' => 'Event',
        'promotion' => 'Promotion',
    ],
    'priorities' => [
        'low' => 'Low',
        'normal' => 'Normal',
        'high' => 'High',
        'critical' => 'Critical',
    ],
    'statuses' => [
        'draft' => 'Draft',
        'published' => 'Published',
        'archived' => 'Archived',
    ],
    'messages' => [
        'saved' => 'Announcement saved.',
        'published' => 'Announcement published.',
        'archived' => 'Announcement archived.',
        'deleted' => 'Draft deleted.',
        'acknowledged' => 'Thank you. Your acknowledgement is recorded.',
        'dismissed' => 'Announcement hidden.',
    ],
    'errors' => [
        'not_draft' => 'Only a draft can be published or deleted. Archive a published announcement instead.',
        'archived' => 'This announcement is archived and can no longer be changed.',
        'ended' => 'The end date has passed. Change the dates before publishing.',
        'ends_before_start' => 'The end date must be after the start date.',
        'no_acknowledgement' => 'This announcement does not ask for an acknowledgement.',
        'not_dismissible' => 'This announcement cannot be hidden.',
        'acknowledge_first' => 'Please acknowledge this announcement before hiding it.',
    ],
];

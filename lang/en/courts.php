<?php

// Court tracker (Phase 12) — API messages.
return [
    'disabled' => 'The court tracker is not available.',

    'record_saved' => 'Court record saved.',
    'record_refreshed' => 'Court record updated from the court data provider.',
    'entry_saved' => 'Entry saved.',
    'entry_deleted' => 'Entry deleted.',
    'cause_list_saved' => 'Cause list entry saved.',
    'cause_list_removed' => 'Cause list entry removed.',

    'court_added' => 'Court added.',
    'court_already_listed' => 'This court is already listed.',
    'court_saved' => 'Court saved.',
    'courtroom_added' => 'Court room added.',
    'courtroom_already_listed' => 'This court room is already listed.',
    'courtroom_saved' => 'Court room saved.',

    'report_saved' => 'Update shared with other advocates.',
    'report_removed' => 'Report removed.',

    'provider_saved' => 'Court data provider saved.',
    'test_ok' => 'Connection works.',
    'test_failed' => 'Connection failed.',
    'settings_saved' => 'Court tracker settings saved.',
    'reporter_saved' => 'Decision saved.',
    'reporter_cleared' => 'Decision removed.',

    'no_provider' => 'No court data provider is connected. Enter the court record by hand.',
    'cnr_required' => 'Add the CNR number to the case first.',
    'refresh_too_soon' => 'This case was refreshed a moment ago. Try again shortly.',
    'refresh_failed' => 'The court data provider could not return this case. Nothing was changed.',
    'entry_not_editable' => 'This entry came from a court data provider and cannot be changed by hand.',
    'case_archived' => 'This case is archived. Restore it to change its court record.',
    'document_not_in_case' => 'Choose a document of this case.',
    'court_inactive' => 'This court was removed from the directory by the administrator.',
    'courtroom_inactive' => 'This court room was removed from the directory by the administrator.',
    'court_exists' => 'Another court is already listed under this name and city.',
    'courtroom_exists' => 'This court already has a court room with this name.',

    'reporting' => [
        'blocked' => 'You cannot post updates to the court room board. Contact support if you think this is a mistake.',
        'approval_required' => 'Only approved advocates can post updates to the court room board.',
    ],

    'validation' => [
        'case_reference' => 'Enter the case number as printed on the cause list (it must contain a number). Do not enter names.',
        'item_or_reference' => 'Enter the item number or the case number being heard.',
        'range' => 'Choose a range of at most :days days.',
    ],
];

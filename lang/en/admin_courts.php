<?php

// Phase 16, module group D.
return [
    'deleted' => 'Court deleted.',
    'preview_ready' => 'CSV checked. Nothing has been saved yet: review the rows and commit.',
    'imported' => ':created courts added, :skipped skipped because they are already listed.',
    'preview' => [
        'repeated_in_file' => 'The same court appears earlier in this file (line :line).',
        'already_listed' => 'This court is already in the directory.',
    ],
    'errors' => [
        'court_in_use' => 'This court is in use (court rooms, cause lists, board reports, cases or hearings refer to it). Deactivate it instead.',
        'csv_unreadable' => 'The CSV file could not be read.',
        'csv_header' => 'The first line must name the columns. Allowed columns: :columns (name and type are required).',
        'csv_too_many_rows' => 'A CSV file can hold at most :max courts.',
        'csv_empty' => 'The CSV file has no courts.',
    ],
];

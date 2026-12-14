<?php

namespace App\Enums;

/** Status of one generated report (Phase 17, D18). `unavailable` = the report type's data source does not exist yet. */
enum ReportRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Failed = 'failed';
    case Unavailable = 'unavailable';

    /** A run that may be queued again by "run now". */
    public function retryable(): bool
    {
        return $this === self::Failed || $this === self::Unavailable;
    }
}

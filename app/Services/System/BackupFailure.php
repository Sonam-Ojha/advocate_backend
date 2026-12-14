<?php

namespace App\Services\System;

use RuntimeException;
use Throwable;

/** A backup step failed with a stable error code (Phase 19, D8). The message never holds a path or connection detail. */
class BackupFailure extends RuntimeException
{
    public function __construct(public readonly string $errorCode, ?Throwable $previous = null)
    {
        parent::__construct('Backup failed: '.$errorCode, 0, $previous);
    }
}

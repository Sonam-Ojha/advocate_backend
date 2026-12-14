<?php

namespace App\Jobs;

use App\Models\LegalImportRun;
use App\Services\Ai\Legal\Import\LegalImports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Executes one queued import run of the legal reference library (judgments
 * from an open dataset, an update check or a re-index). The run row records
 * the outcome; a crash marks it failed instead of leaving it "running".
 */
class RunLegalImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly int $runId) {}

    public function handle(LegalImports $imports): void
    {
        $run = LegalImportRun::query()->find($this->runId);
        if ($run !== null) {
            $imports->run($run);
        }
    }

    public function failed(?Throwable $e): void
    {
        LegalImportRun::query()->whereKey($this->runId)->whereIn('status', [LegalImportRun::STATUS_QUEUED, LegalImportRun::STATUS_RUNNING])
            ->update(['status' => LegalImportRun::STATUS_FAILED, 'finished_at' => now()]);
    }
}

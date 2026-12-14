<?php

namespace App\Jobs;

use App\Services\Reports\ReportRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Generates one scheduled business report run (Phase 17, D18). Safe to retry: ReportRunner::generate() only claims a run that
 * is still `queued`, and the Notifier never sends a channel twice for the same run.
 */
class GenerateReportRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $runId) {}

    public function handle(ReportRunner $runner): void
    {
        $runner->generate($this->runId);
    }
}

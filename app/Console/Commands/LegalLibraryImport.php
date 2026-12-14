<?php

namespace App\Console\Commands;

use App\Models\LegalImportRun;
use App\Services\Ai\Legal\Import\LegalImports;
use App\Services\Ai\Legal\LegalLibraryIndex;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Runs a legal reference library import from the command line (the same code
 * the Super Admin screen queues): the act catalogue, judgments from the open
 * datasets, an update check or a re-index. Prints what really happened.
 */
class LegalLibraryImport extends Command
{
    protected $signature = 'legalworkspace:legal-import
        {type : catalogue | sc_open_data | hc_open_data | update_check | reindex | status}
        {--year= : Decision year (judgments)}
        {--court= : High Court code, e.g. 7_26 (hc_open_data)}
        {--bench= : Bench folder, e.g. dhcdb (hc_open_data)}
        {--limit=25 : How many judgments}
        {--offset=0 : Skip this many first}
        {--min-size-kb=0 : Skip PDFs smaller than this (hc_open_data)}';

    protected $description = 'Import into the legal reference library (act catalogue, open-data judgments, updates, index)';

    public function handle(LegalImports $imports, LegalLibraryIndex $index): int
    {
        $type = (string) $this->argument('type');
        if ($type === 'status') {
            $this->line((string) json_encode($index->stats(), JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        try {
            config(['queue.default' => 'sync']);
            $run = match ($type) {
                'catalogue' => $imports->importCatalogue(null)['run'],
                LegalImportRun::TYPE_UPDATE_CHECK => $imports->startUpdateCheck(null),
                LegalImportRun::TYPE_REINDEX => $imports->startReindex(null),
                LegalImportRun::TYPE_SUPREME_COURT => $imports->startJudgments($type, [
                    'year' => $this->option('year'), 'limit' => $this->option('limit'), 'offset' => $this->option('offset'),
                ], null),
                LegalImportRun::TYPE_HIGH_COURT => $imports->startJudgments($type, [
                    'year' => $this->option('year'), 'court' => $this->option('court'), 'bench' => $this->option('bench'),
                    'limit' => $this->option('limit'), 'offset' => $this->option('offset'), 'min_size_kb' => $this->option('min-size-kb'),
                ], null),
                default => null,
            };
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                $this->error(implode(' ', $messages));
            }

            return self::INVALID;
        }
        if ($run === null) {
            $this->error('Unknown type.');

            return self::INVALID;
        }

        $run->refresh();
        $this->line((string) json_encode([
            'run' => $run->uuid,
            'type' => $run->type,
            'status' => $run->status,
            'requested' => $run->requested,
            'created' => $run->created_count,
            'updated' => $run->updated_count,
            'unchanged' => $run->unchanged_count,
            'failed' => $run->failed_count,
            'errors' => $run->errors ?? [],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return in_array($run->status, [LegalImportRun::STATUS_COMPLETED, LegalImportRun::STATUS_PARTIAL], true) ? self::SUCCESS : self::FAILURE;
    }
}

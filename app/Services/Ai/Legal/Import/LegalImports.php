<?php

namespace App\Services\Ai\Legal\Import;

use App\Jobs\IndexLegalSource;
use App\Jobs\RunLegalImport;
use App\Models\LegalImportRun;
use App\Models\LegalSource;
use App\Models\User;
use App\Services\Ai\Legal\LegalLibraryImporter;
use App\Services\Ai\Legal\LegalLibraryIndex;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Import runs of the legal reference library: every import (a file, the act
 * catalogue, judgments from an open dataset, an update check, a re-index) is
 * one `legal_import_runs` row saying what was asked for and what really
 * happened. Counts are of entries actually written after their checks passed;
 * an item that fails is counted as failed with a reason code, never as
 * imported.
 */
class LegalImports
{
    /** Adapters by run type. */
    public const SOURCES = [
        LegalImportRun::TYPE_SUPREME_COURT => SupremeCourtOpenData::class,
        LegalImportRun::TYPE_HIGH_COURT => HighCourtOpenData::class,
    ];

    public function __construct(
        private readonly LegalLibraryImporter $importer,
        private readonly ActCatalogue $catalogue,
        private readonly LegalLibraryIndex $index,
    ) {}

    public function source(string $type): JudgmentSource
    {
        return app(self::SOURCES[$type]);
    }

    /**
     * Queues a judgment import from an open dataset.
     *
     * @param  array<string, mixed>  $params
     */
    public function startJudgments(string $type, array $params, ?User $by): LegalImportRun
    {
        $params = Validator::make($params, $this->source($type)->rules())->validate();
        // Numbers are stored as numbers whether they came from a form or the command line.
        $params = array_map(fn ($value) => is_string($value) && ctype_digit($value) ? (int) $value : $value, $params);

        return $this->queue($type, $params, $by);
    }

    public function startUpdateCheck(?User $by): LegalImportRun
    {
        return $this->queue(LegalImportRun::TYPE_UPDATE_CHECK, [], $by);
    }

    public function startReindex(?User $by): LegalImportRun
    {
        return $this->queue(LegalImportRun::TYPE_REINDEX, [], $by);
    }

    /**
     * Imports a JSON payload now (small, already on this server) and records it as a run.
     *
     * @param  array<string, mixed>  $payload
     * @return array{run: LegalImportRun, result: array<string, mixed>}
     */
    public function importPayload(array $payload, ?User $by, string $type = LegalImportRun::TYPE_FILE, string $publication = LegalSource::PUBLICATION_PUBLISHED): array
    {
        // Phase 16: entries created now get $publication (drafts when an admin without `legal.approve` imports them);
        // entries that already exist keep their own publication status.
        $result = $this->importer->import($payload, $by, $publication);
        $run = LegalImportRun::query()->create([
            'type' => $type,
            'params' => null,
            'status' => LegalImportRun::STATUS_COMPLETED,
            'requested' => count($result['results']),
            'created_count' => $result['created'],
            'updated_count' => $result['updated'],
            'unchanged_count' => $result['unchanged'],
            'failed_count' => 0,
            'started_by' => $by?->id,
            'started_at' => now(),
            'finished_at' => now(),
        ]);
        foreach ($result['results'] as $item) {
            if ($item['outcome'] !== LegalLibraryImporter::UNCHANGED) {
                IndexLegalSource::dispatch($item['source']->id);
            }
        }

        return ['run' => $run, 'result' => $result];
    }

    /** Adds the official act catalogue (links and facts, no text). */
    public function importCatalogue(?User $by): array
    {
        return $this->importPayload(['sources' => $this->catalogue->sources()], $by, LegalImportRun::TYPE_CATALOGUE);
    }

    /** Executes a queued run. Never throws: the outcome is recorded on the run. */
    public function run(LegalImportRun $run): LegalImportRun
    {
        if ($run->status !== LegalImportRun::STATUS_QUEUED) {
            return $run;
        }
        $run->forceFill(['status' => LegalImportRun::STATUS_RUNNING, 'started_at' => now()])->save();
        $tally = ['requested' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'failed' => 0, 'errors' => []];

        try {
            match ($run->type) {
                LegalImportRun::TYPE_UPDATE_CHECK => $this->checkUpdates($run, $tally),
                LegalImportRun::TYPE_REINDEX => $this->reindex($run, $tally),
                default => $this->importJudgments($run, $tally),
            };
            $status = match (true) {
                $tally['failed'] === 0 => LegalImportRun::STATUS_COMPLETED,
                $tally['failed'] < $tally['requested'] => LegalImportRun::STATUS_PARTIAL,
                default => LegalImportRun::STATUS_FAILED,
            };
        } catch (LegalImportException $e) {
            $tally['errors'][] = ['item' => null, 'code' => $e->errorCode];
            $status = LegalImportRun::STATUS_FAILED;
        } catch (Throwable $e) {
            report($e);
            $tally['errors'][] = ['item' => null, 'code' => LegalImportException::INVALID];
            $status = LegalImportRun::STATUS_FAILED;
        }

        $this->save($run, $tally, $status);

        return $run;
    }

    /** @param  array<string, mixed>  $tally */
    private function importJudgments(LegalImportRun $run, array &$tally): void
    {
        $source = $this->source($run->type);
        $params = (array) $run->params;
        $candidates = $source->candidates($params);
        if ($candidates === []) {
            throw new LegalImportException(LegalImportException::NOTHING_FOUND);
        }
        $tally['requested'] = count($candidates);
        $this->save($run, $tally, LegalImportRun::STATUS_RUNNING);

        foreach ($candidates as $candidate) {
            $this->importOne($source, $candidate, $params, $run, $tally);
            $this->save($run, $tally, LegalImportRun::STATUS_RUNNING);
        }
    }

    /**
     * Re-imports entries whose file at the origin changed since they were imported.
     *
     * @param  array<string, mixed>  $tally
     */
    private function checkUpdates(LegalImportRun $run, array &$tally): void
    {
        $entries = LegalSource::query()->whereIn('origin', array_keys(self::SOURCES))->whereNotNull('external_id')->orderBy('id');
        $tally['requested'] = (clone $entries)->count();
        $this->save($run, $tally, LegalImportRun::STATUS_RUNNING);

        foreach ($entries->cursor() as $entry) {
            $source = $this->source($entry->origin);
            try {
                $remote = $source->remoteVersion($entry->external_id);
                if ($remote !== null && $remote === $entry->remote_version) {
                    $entry->forceFill(['fetched_at' => now()])->save();
                    $tally['unchanged']++;
                } elseif ($remote === null) {
                    throw new LegalImportException(LegalImportException::PDF_MISSING);
                } else {
                    $located = $source->locate($entry->external_id);
                    $this->importOne($source, $located['candidate'], $located['params'], $run, $tally);
                }
            } catch (LegalImportException $e) {
                $this->fail($tally, $entry->external_id, $e->errorCode);
            }
            $this->save($run, $tally, LegalImportRun::STATUS_RUNNING);
        }
    }

    /** @param  array<string, mixed>  $tally */
    private function reindex(LegalImportRun $run, array &$tally): void
    {
        $entries = $this->index->pending()->orderBy('id');
        $tally['requested'] = (clone $entries)->count();
        $this->save($run, $tally, LegalImportRun::STATUS_RUNNING);

        foreach ($entries->get() as $entry) {
            $this->index->ensure($entry);
            if ($entry->refresh()->indexed_at !== null) {
                $tally['updated']++;
            } else {
                $this->fail($tally, $entry->external_id ?? $entry->title, LegalImportException::EMBEDDINGS_UNAVAILABLE);
            }
            $this->save($run, $tally, LegalImportRun::STATUS_RUNNING);
        }
    }

    /**
     * @param  array{id: string, key: string, size: int, etag: ?string}  $candidate
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $tally
     */
    private function importOne(JudgmentSource $source, array $candidate, array $params, LegalImportRun $run, array &$tally): void
    {
        try {
            $payload = $source->fetch($candidate, $params);
            $result = $this->importer->import($payload, $run->starter);
            $item = $result['results'][0];
            $tally[$item['outcome']]++;
            if ($item['outcome'] !== LegalLibraryImporter::UNCHANGED) {
                IndexLegalSource::dispatch($item['source']->id);
            }
        } catch (LegalImportException $e) {
            $this->fail($tally, $candidate['id'], $e->errorCode);
        } catch (ValidationException) {
            $this->fail($tally, $candidate['id'], LegalImportException::INVALID);
        } catch (Throwable $e) {
            report($e);
            $this->fail($tally, $candidate['id'], LegalImportException::INVALID);
        }
    }

    /** @param  array<string, mixed>  $tally */
    private function fail(array &$tally, ?string $item, string $code): void
    {
        $tally['failed']++;
        if (count($tally['errors']) < LegalImportRun::MAX_ERRORS) {
            $tally['errors'][] = ['item' => $item !== null ? mb_substr($item, 0, 190) : null, 'code' => $code];
        }
    }

    /** @param  array<string, mixed>  $tally */
    private function save(LegalImportRun $run, array $tally, string $status): void
    {
        $run->forceFill([
            'status' => $status,
            'requested' => $tally['requested'],
            'created_count' => $tally['created'],
            'updated_count' => $tally['updated'],
            'unchanged_count' => $tally['unchanged'],
            'failed_count' => $tally['failed'],
            'errors' => $tally['errors'] !== [] ? $tally['errors'] : null,
            'finished_at' => $status === LegalImportRun::STATUS_RUNNING ? null : now(),
        ])->save();
    }

    /** @param  array<string, mixed>  $params */
    private function queue(string $type, array $params, ?User $by): LegalImportRun
    {
        $run = LegalImportRun::query()->create([
            'type' => $type,
            'params' => $params !== [] ? $params : null,
            'status' => LegalImportRun::STATUS_QUEUED,
            'started_by' => $by?->id,
        ]);
        RunLegalImport::dispatch($run->id);

        return $run;
    }
}

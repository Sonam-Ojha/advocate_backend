<?php

namespace App\Services\Courts;

use App\Enums\CaseActivityType;
use App\Enums\CourtDataSource;
use App\Enums\CourtEntryKind;
use App\Models\CourtCaseEntry;
use App\Models\CourtCaseTracking;
use App\Models\Document;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Practice\CaseActivityLogger;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * The court record of a case (Phase 12): what the court says about it
 * (status, stage, dates), its hearing history and its orders. The advocate
 * fills it in by hand; when a court data provider is in use, "refresh" brings
 * it from there by CNR number. Every value keeps its source, and a refresh
 * never touches what was typed by hand in the history or orders.
 *
 * The court record never changes the diary: hearings and reminders stay
 * with HearingSchedule. Callers resolve the case through PracticeAccess first.
 */
class CourtTracking
{
    public function __construct(
        private readonly CourtProviders $providers,
        private readonly CourtSettings $settings,
        private readonly CaseActivityLogger $activity,
    ) {}

    public function tracking(LegalCase $case): ?CourtCaseTracking
    {
        return CourtCaseTracking::query()->with('editor')->where('case_id', $case->id)->first();
    }

    /**
     * Saves what the advocate read from the court (always source "manual").
     *
     * @param  array<string, mixed>  $data  CourtCaseTracking::FIELDS
     */
    public function saveManual(LegalCase $case, array $data, User $actor): CourtCaseTracking
    {
        $tracking = $this->tracking($case) ?? $this->blank($case);
        foreach (CourtCaseTracking::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $tracking->{$field} = $data[$field];
            }
        }
        $tracking->source = CourtDataSource::Manual;
        $tracking->provider = null;
        $tracking->updated_by = $actor->id;
        $tracking->save();

        $this->activity->log($case, CaseActivityType::CourtRecordUpdated, $actor, ['source' => CourtDataSource::Manual->value, 'what' => 'status']);

        return $tracking->setRelation('editor', $actor);
    }

    /**
     * Brings the court record from the provider in use, by CNR number.
     * Refuses when there is no provider or no CNR; a provider failure is
     * stored as a code on the record and returned as 502 with that code.
     */
    public function refresh(LegalCase $case, User $actor): CourtCaseTracking
    {
        $provider = $this->providers->active();
        if ($provider === null) {
            ApiAbort::with(__('courts.no_provider'), 'court_provider_unavailable', 409);
        }
        $cnr = (string) $case->cnr_number;
        if ($cnr === '') {
            ApiAbort::with(__('courts.cnr_required'), 'court_cnr_required', 422);
        }

        $tracking = $this->tracking($case) ?? $this->blank($case);
        $cooldown = $this->settings->refreshCooldownSeconds();
        if ($cooldown > 0 && $tracking->sync_attempted_at?->gt(now()->subSeconds($cooldown))) {
            ApiAbort::with(__('courts.refresh_too_soon'), 'court_refresh_too_soon', 429);
        }

        try {
            $data = $this->providers->caseByCnr($provider, $cnr, $actor);
        } catch (CourtProviderException $e) {
            if ($tracking->exists) {
                $tracking->forceFill(['sync_attempted_at' => now(), 'last_sync_error' => $e->errorCode])->save();
            }
            throw new HttpResponseException(ApiResponse::error(__('courts.refresh_failed'), 'court_refresh_failed', 502, meta: ['provider_error' => $e->errorCode]));
        }

        $source = $provider->key->source();

        DB::transaction(function () use ($case, $tracking, $data, $source, $provider, $actor) {
            foreach (CourtCaseTracking::FIELDS as $field) {
                $tracking->{$field} = $data->fields[$field] ?? null;
            }
            $tracking->source = $source;
            $tracking->provider = $provider->key->value;
            $tracking->synced_at = now();
            $tracking->sync_attempted_at = now();
            $tracking->last_sync_error = null;
            $tracking->updated_by = $actor->id;
            $tracking->save();

            $this->storeEntries($case, CourtEntryKind::Hearing, $data->hearings, $source, $provider->key->value);
            $this->storeEntries($case, CourtEntryKind::Order, $data->orders, $source, $provider->key->value);
        });

        $this->activity->log($case, CaseActivityType::CourtRecordUpdated, $actor, ['source' => $source->value, 'what' => 'refresh']);

        return $tracking->setRelation('editor', $actor);
    }

    /**
     * Adds a hearing or an order typed by the advocate.
     *
     * @param  array<string, mixed>  $data
     */
    public function addEntry(LegalCase $case, CourtEntryKind $kind, array $data, ?Document $document, User $actor): CourtCaseEntry
    {
        $entry = new CourtCaseEntry;
        $entry->fill($this->entryFields($kind, $data));
        $entry->organization_id = $case->organization_id;
        $entry->case_id = $case->id;
        $entry->kind = $kind;
        $entry->document_id = $kind === CourtEntryKind::Order ? $document?->id : null;
        $entry->source = CourtDataSource::Manual;
        $entry->created_by = $actor->id;
        $entry->save();

        $this->activity->log($case, CaseActivityType::CourtRecordUpdated, $actor, ['source' => CourtDataSource::Manual->value, 'what' => $kind->value]);

        return $entry;
    }

    /**
     * Only entries typed by hand can be changed; a provider's entries are replaced by the next refresh.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateEntry(CourtCaseEntry $entry, array $data, ?Document $document, bool $documentGiven): CourtCaseEntry
    {
        $this->ensureManual($entry);
        $entry->fill(array_intersect_key($this->entryFields($entry->kind, $data, partial: true), $data));
        if ($documentGiven && $entry->kind === CourtEntryKind::Order) {
            $entry->document_id = $document?->id;
        }
        $entry->save();

        return $entry;
    }

    public function deleteEntry(CourtCaseEntry $entry): void
    {
        $this->ensureManual($entry);
        $entry->delete();
    }

    public function findEntry(LegalCase $case, string $uuid): CourtCaseEntry
    {
        return CourtCaseEntry::query()->where('case_id', $case->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function ensureManual(CourtCaseEntry $entry): void
    {
        if (! $entry->isManual()) {
            ApiAbort::with(__('courts.entry_not_editable'), 'court_entry_not_editable', 409);
        }
    }

    private function blank(LegalCase $case): CourtCaseTracking
    {
        $tracking = new CourtCaseTracking;
        $tracking->organization_id = $case->organization_id;
        $tracking->case_id = $case->id;

        return $tracking;
    }

    /**
     * A refresh updates the provider's earlier entries in place (same
     * reference) and removes the ones it no longer returns; entries typed by
     * hand are left alone.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function storeEntries(LegalCase $case, CourtEntryKind $kind, array $rows, CourtDataSource $source, string $provider): void
    {
        $keep = [];
        foreach ($rows as $row) {
            $entry = CourtCaseEntry::query()->where('case_id', $case->id)->where('kind', $kind->value)->where('external_ref', $row['ref'])->first()
                ?? new CourtCaseEntry;
            $entry->organization_id = $case->organization_id;
            $entry->case_id = $case->id;
            $entry->kind = $kind;
            $entry->external_ref = $row['ref'];
            $entry->entry_date = $row['date'];
            $entry->title = $row['title'] ?? null;
            $entry->details = $row['details'] ?? null;
            $entry->next_date = $row['next_date'] ?? null;
            $entry->judge = $row['judge'] ?? null;
            $entry->order_url = $row['url'] ?? null;
            $entry->source = $source;
            $entry->provider = $provider;
            $entry->save();
            $keep[] = $entry->id;
        }

        CourtCaseEntry::query()
            ->where('case_id', $case->id)
            ->where('kind', $kind->value)
            ->where('source', '!=', CourtDataSource::Manual->value)
            ->whereNotIn('id', $keep)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function entryFields(CourtEntryKind $kind, array $data, bool $partial = false): array
    {
        $fields = [
            'entry_date' => $data['entry_date'] ?? null,
            'title' => $data['title'] ?? null,
            'details' => $data['details'] ?? null,
            'judge' => $data['judge'] ?? null,
            'next_date' => $kind === CourtEntryKind::Hearing ? ($data['next_date'] ?? null) : null,
            'order_url' => $kind === CourtEntryKind::Order ? ($data['order_url'] ?? null) : null,
        ];
        if ($partial && ! array_key_exists('entry_date', $data)) {
            unset($fields['entry_date']);
        }

        return $fields;
    }
}

<?php

namespace App\Services\Documents;

use App\Enums\CaseActivityType;
use App\Enums\DocumentAccessLevel;
use App\Enums\DocumentActivityType;
use App\Models\Client;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\User;
use App\Notifications\Account\DocumentSharedNotification;
use App\Services\Practice\CaseActivityLogger;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Shares documents with the clients of their own case. A client sees a shared
 * document in the client portal once their client record is linked to a
 * portal account (accepted invitation). Restricted and archived documents
 * cannot be shared; unsharing takes effect immediately.
 */
class DocumentSharing
{
    public function __construct(
        private readonly DocumentActivityLogger $activity,
        private readonly CaseActivityLogger $caseActivity,
    ) {}

    /**
     * Makes the document shared with exactly these clients (by uuid).
     *
     * @param  array<int, string>  $clientUuids
     * @return array{added: array<int, string>, removed: array<int, string>}
     */
    public function set(Document $document, array $clientUuids, User $actor): array
    {
        $document->loadMissing('legalCase.clients.user');

        if ($clientUuids !== [] && $document->isArchived()) {
            ApiAbort::with(__('documents.archived'), 'document_archived', 409);
        }
        if ($clientUuids !== [] && $document->access_level === DocumentAccessLevel::Restricted) {
            ApiAbort::with(__('documents.restricted_not_shareable'), 'document_restricted', 409);
        }

        // Only clients on this case (and not archived) can receive it.
        // toBase(): Eloquent's only() would filter by primary key instead of by these uuid keys.
        $caseClients = $document->legalCase->clients->whereNull('archived_at')->keyBy('uuid')->toBase();
        $unknown = array_diff($clientUuids, $caseClients->keys()->all());
        if ($unknown !== []) {
            ApiAbort::with(__('documents.share_case_clients_only'), 'validation_error', 422);
        }
        $wanted = $caseClients->only($clientUuids);

        $current = $document->activeShares()->with('client')->get()->keyBy(fn (DocumentShare $s) => $s->client->uuid);

        $added = $wanted->keys()->diff($current->keys())->values();
        $removed = $current->keys()->diff($wanted->keys())->values();

        DB::transaction(function () use ($document, $wanted, $added, $removed, $current, $actor) {
            foreach ($added as $uuid) {
                $document->shares()->updateOrCreate(
                    ['client_id' => $wanted[$uuid]->id],
                    ['shared_by' => $actor->id, 'shared_at' => now(), 'revoked_at' => null, 'revoked_by' => null],
                );
            }
            foreach ($removed as $uuid) {
                $current[$uuid]->update(['revoked_at' => now(), 'revoked_by' => $actor->id]);
            }
        });

        if ($added->isNotEmpty()) {
            $names = $added->map(fn ($uuid) => $wanted[$uuid]->name)->all();
            $this->activity->log($document, DocumentActivityType::Shared, $actor, ['clients' => $names]);
            $this->caseActivity->log($document->legalCase, CaseActivityType::DocumentShared, $actor, [
                'document' => $document->uuid,
                'title' => $document->title,
            ]);
            $added->each(function ($uuid) use ($wanted, $document) {
                /** @var Client $client */
                $client = $wanted[$uuid];
                $client->user?->notify(new DocumentSharedNotification($document->title, $document->legalCase->title));
            });
        }
        if ($removed->isNotEmpty()) {
            $this->activity->log($document, DocumentActivityType::Unshared, $actor, [
                'clients' => $removed->map(fn ($uuid) => $current[$uuid]->client->name)->all(),
            ]);
        }

        return ['added' => $added->all(), 'removed' => $removed->all()];
    }

    /** Ends every share (used when a document is restricted). */
    public function revokeAll(Document $document, User $actor): void
    {
        if ($document->activeShares()->exists()) {
            $this->set($document, [], $actor);
        }
    }
}

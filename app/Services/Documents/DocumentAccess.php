<?php

namespace App\Services\Documents;

use App\Enums\ChamberPermission;
use App\Enums\DocumentAccessLevel;
use App\Models\Document;
use App\Models\User;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Document permissions. Every document query starts here.
 *
 * Advocates: a document is reachable only through a case they can open
 * (PracticeAccess: practice + responsible advocate). "restricted" documents
 * are further limited to their uploader and members with documents.restricted.
 *
 * Clients: only documents actively shared with a client record linked to
 * their account, on a case they can open (ClientPortalAccess), never archived
 * or restricted ones.
 *
 * Anything out of scope answers 404 (existence is not revealed).
 */
class DocumentAccess
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ClientPortalAccess $portal,
    ) {}

    /** @return Builder<Document> */
    public function documents(PracticeContext $context): Builder
    {
        return Document::query()
            ->where('documents.organization_id', $context->organization->id)
            ->whereIn('documents.case_id', $this->practice->cases($context)->select('cases.id'))
            ->when(! $context->can(ChamberPermission::RestrictedDocuments), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('documents.access_level', DocumentAccessLevel::CaseTeam->value)
                ->orWhere('documents.uploaded_by', $context->user->id)));
    }

    public function find(PracticeContext $context, string $uuid): Document
    {
        return $this->documents($context)->where('documents.uuid', $uuid)->firstOrFail();
    }

    /** Only the uploader and members with documents.restricted may restrict or open up a document. */
    public function canChangeAccess(PracticeContext $context, Document $document): bool
    {
        return $context->can(ChamberPermission::RestrictedDocuments) || $document->uploaded_by === $context->user->id;
    }

    /** @return Builder<Document> */
    public function forClient(User $user): Builder
    {
        return Document::query()
            ->whereNull('documents.archived_at')
            ->where('documents.access_level', DocumentAccessLevel::CaseTeam->value)
            ->whereNotNull('documents.current_version_id')
            ->whereIn('documents.case_id', $this->portal->cases($user)->select('cases.id'))
            ->whereHas('activeShares', fn (Builder $q) => $q->whereHas('client', fn (Builder $c) => $c
                ->where('clients.user_id', $user->id)
                ->whereNull('clients.archived_at')));
    }

    public function findForClient(User $user, string $uuid): Document
    {
        return $this->forClient($user)->where('documents.uuid', $uuid)->firstOrFail();
    }
}

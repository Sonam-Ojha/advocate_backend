<?php

namespace App\Services\Network;

use App\Enums\CaseActivityType;
use App\Enums\ChamberPermission;
use App\Enums\DocumentAccessLevel;
use App\Enums\ReferralEventType;
use App\Enums\ReferralStatus;
use App\Models\AdvocateNetworkProfile;
use App\Models\CaseReferral;
use App\Models\CaseReferralFile;
use App\Models\Document;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Documents\DocumentAccess;
use App\Services\Documents\DocumentFiles;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Case referrals between advocates (Phase 13).
 *
 * What protects the client:
 *  - nothing is sent without the sender confirming the client's consent
 *    (stored with its time and an optional note);
 *  - a referral carries only what the sender typed and COPIES of the files
 *    the sender chose. The recipient never gets a link into the sender's
 *    practice: not the case, not its documents, not its clients;
 *  - a case document is copied only when the sender can open it, may share
 *    documents (documents.share) and it is not restricted;
 *  - the recipient sees file names and can download only after accepting, and
 *    loses that the moment the referral is rejected or withdrawn;
 *  - every step is written to case_referral_events (who, what, when).
 *
 * A second open referral of the same matter to the same advocate is refused
 * (unique dedupe_key); answering is atomic, so a referral is accepted or
 * rejected once.
 */
class Referrals
{
    public function __construct(
        private readonly Connections $connections,
        private readonly PracticeAccess $practice,
        private readonly DocumentAccess $documents,
        private readonly DocumentFiles $files,
        private readonly CaseActivityLogger $timeline,
        private readonly NetworkNotices $notices,
    ) {}

    /** @return Builder<CaseReferral> */
    public function sent(User $user): Builder
    {
        return CaseReferral::query()->where('from_user_id', $user->id);
    }

    /** @return Builder<CaseReferral> */
    public function received(User $user): Builder
    {
        return CaseReferral::query()->where('to_user_id', $user->id);
    }

    /** A referral this advocate sent or received; anything else does not exist for them. */
    public function find(User $user, string $uuid): CaseReferral
    {
        return CaseReferral::query()->where('uuid', $uuid)
            ->where(fn (Builder $q) => $q->where('from_user_id', $user->id)->orWhere('to_user_id', $user->id))
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data  validated
     * @param  array<int, UploadedFile>  $uploads  validated with the DocumentFile rule
     */
    public function create(User $from, User $to, array $data, array $uploads, ?PracticeContext $context): CaseReferral
    {
        if ($from->id === $to->id) {
            ApiAbort::with(__('network.errors.refer_self'), 'referral_self', 422);
        }
        // Referrals go to a connection, or to an advocate who chose to be found.
        if (! $this->connections->areConnected($from->id, $to->id)
            && ! AdvocateNetworkProfile::query()->where('user_id', $to->id)->where('is_listed', true)->exists()) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
        if (! ($data['consent_confirmed'] ?? false)) {
            throw ValidationException::withMessages(['consent_confirmed' => __('network.errors.consent_required')]);
        }

        $limit = (int) config('legalworkspace.network.daily_referrals', 20);
        if ($this->sent($from)->where('created_at', '>=', CarbonImmutable::now()->subDay())->count() >= $limit) {
            ApiAbort::with(__('network.errors.referral_limit', ['count' => $limit]), 'referral_limit', 429);
        }

        $case = null;
        $documents = collect();
        if (! empty($data['case'])) {
            if ($context === null) {
                throw (new ModelNotFoundException)->setModel(LegalCase::class);
            }
            $case = $this->practice->findCase($context, (string) $data['case']);
            $this->practice->authorize($context, ChamberPermission::ManageCases);
            $documents = $this->caseDocuments($context, $case, (array) ($data['documents'] ?? []));
        } elseif (! empty($data['documents'])) {
            throw ValidationException::withMessages(['documents' => __('network.errors.documents_need_case')]);
        }

        $max = (int) config('legalworkspace.network.referral_max_files', 10);
        if ($documents->count() + count($uploads) > $max) {
            throw ValidationException::withMessages(['files' => __('network.errors.too_many_files', ['count' => $max])]);
        }

        $dedupe = hash('sha256', $from->id.'|'.$to->id.'|'.($case ? 'case:'.$case->id : 'title:'.mb_strtolower(trim((string) $data['title']))));

        try {
            $referral = DB::transaction(function () use ($from, $to, $data, $case, $dedupe) {
                $referral = new CaseReferral;
                $referral->forceFill([
                    'reference' => 'PENDING-'.Str::uuid()->toString(),
                    'from_user_id' => $from->id,
                    'to_user_id' => $to->id,
                    'organization_id' => $case?->organization_id,
                    'case_id' => $case?->id,
                    'title' => trim((string) $data['title']),
                    'case_reference' => $data['case_reference'] ?? null,
                    'court' => $data['court'] ?? null,
                    'case_type' => $data['case_type'],
                    'description' => trim((string) $data['description']),
                    'consent_confirmed' => true,
                    'consent_confirmed_at' => now(),
                    'consent_note' => $data['consent_note'] ?? null,
                    'status' => ReferralStatus::Pending,
                    'dedupe_key' => $dedupe,
                ])->save();
                $referral->forceFill(['reference' => sprintf('REF-%s-%06d', now()->format('Y'), $referral->id)])->save();

                return $referral;
            });
        } catch (UniqueConstraintViolationException) {
            ApiAbort::with(__('network.errors.referral_duplicate'), 'referral_duplicate', 409);
        }

        $this->event($referral, $from, ReferralEventType::Created, [
            'linked_case' => $case !== null,
            'consent_confirmed' => true,
            'documents' => $documents->count(),
            'uploads' => count($uploads),
        ]);
        foreach ($documents as $document) {
            $this->copyDocument($referral, $document, $from);
        }
        foreach ($uploads as $upload) {
            $this->storeUpload($referral, $upload, $from);
        }
        if ($case !== null) {
            // The sender's own timeline; never visible to the client.
            $this->timeline->log($case, CaseActivityType::Referred, $from, ['reference' => $referral->reference, 'to' => $to->name], false);
        }
        $this->notices->referral($referral, 'received', $from, $to);

        return $referral;
    }

    public function respond(User $user, string $uuid, bool $accept, ?string $note): CaseReferral
    {
        $referral = $this->received($user)->where('uuid', $uuid)->firstOrFail();
        $status = $accept ? ReferralStatus::Accepted : ReferralStatus::Rejected;
        // One atomic change: a referral answered twice (two taps, two devices) is answered once.
        $changed = CaseReferral::query()->whereKey($referral->id)->where('status', ReferralStatus::Pending->value)->update([
            'status' => $status->value,
            'response_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
            'responded_at' => now(),
            'closed_at' => $accept ? null : now(),
            'dedupe_key' => $accept ? $referral->dedupe_key : null,
            'updated_at' => now(),
        ]);
        if ($changed === 0) {
            ApiAbort::with(__('network.errors.referral_not_pending'), 'referral_not_pending', 409);
        }
        $referral->refresh();
        $this->event($referral, $user, $accept ? ReferralEventType::Accepted : ReferralEventType::Rejected);
        $this->notices->referral($referral, $accept ? 'accepted' : 'rejected', $user, $referral->sender);

        return $referral;
    }

    /** The sender takes the referral back (while it waits or after it was accepted). */
    public function withdraw(User $user, string $uuid): CaseReferral
    {
        $referral = $this->sent($user)->where('uuid', $uuid)->firstOrFail();
        $this->close($referral, [ReferralStatus::Pending, ReferralStatus::Accepted], ReferralStatus::Withdrawn);
        $this->event($referral, $user, ReferralEventType::Withdrawn);
        $this->notices->referral($referral, 'withdrawn', $user, $referral->recipient);

        return $referral;
    }

    /** Either advocate marks an accepted referral as done. */
    public function complete(User $user, string $uuid): CaseReferral
    {
        $referral = $this->find($user, $uuid);
        $this->close($referral, [ReferralStatus::Accepted], ReferralStatus::Completed);
        $this->event($referral, $user, ReferralEventType::Completed);
        $this->notices->referral($referral, 'completed', $user, $referral->from_user_id === $user->id ? $referral->recipient : $referral->sender);

        return $referral;
    }

    /** The recipient opened the referral for the first time. */
    public function markViewed(CaseReferral $referral, User $user): void
    {
        if ($referral->to_user_id === $user->id
            && ! $referral->events()->where('type', ReferralEventType::Viewed->value)->where('actor_id', $user->id)->exists()) {
            $this->event($referral, $user, ReferralEventType::Viewed);
        }
    }

    public function addUpload(User $user, string $uuid, UploadedFile $upload, ?string $title = null): CaseReferralFile
    {
        $referral = $this->editableBySender($user, $uuid);
        $this->ensureRoom($referral, 1);

        return $this->storeUpload($referral, $upload, $user, $title);
    }

    public function addCaseDocument(User $user, string $uuid, string $documentUuid, ?PracticeContext $context): CaseReferralFile
    {
        $referral = $this->editableBySender($user, $uuid);
        if ($referral->case_id === null || $context === null || $context->organization->id !== $referral->organization_id) {
            throw ValidationException::withMessages(['document' => __('network.errors.documents_need_case')]);
        }
        $case = $this->practice->cases($context)->whereKey($referral->case_id)->firstOrFail();
        $document = $this->caseDocuments($context, $case, [$documentUuid])->first();
        $this->ensureRoom($referral, 1);

        return $this->copyDocument($referral, $document, $user);
    }

    public function removeFile(User $user, string $uuid, string $fileUuid): void
    {
        $referral = $this->editableBySender($user, $uuid);
        $file = $referral->files()->whereNull('removed_at')->where('uuid', $fileUuid)->firstOrFail();
        $this->files->disk($file->disk)->delete($file->path);
        $file->forceFill(['removed_at' => now()])->save();
        $this->event($referral, $user, ReferralEventType::FileRemoved, ['file' => $file->uuid]);
    }

    /** The sender always; the recipient only while the referral is accepted or completed. */
    public function canOpenFiles(CaseReferral $referral, User $user): bool
    {
        return $referral->from_user_id === $user->id
            || ($referral->to_user_id === $user->id && in_array($referral->status, [ReferralStatus::Accepted, ReferralStatus::Completed], true));
    }

    public function download(User $user, string $uuid, string $fileUuid, bool $inline): StreamedResponse
    {
        $referral = $this->find($user, $uuid);
        if (! $this->canOpenFiles($referral, $user)) {
            throw (new ModelNotFoundException)->setModel(CaseReferralFile::class);
        }
        $file = $referral->files()->whereNull('removed_at')->where('uuid', $fileUuid)->firstOrFail();
        if ($referral->to_user_id === $user->id) {
            $this->event($referral, $user, ReferralEventType::FileDownloaded, ['file' => $file->uuid]);
        }
        $base = trim((string) preg_replace('/[^\p{L}\p{N}\p{M} ._()-]+/u', '', $file->title)) ?: 'document';
        $name = str_ends_with(mb_strtolower($base), '.'.$file->extension) ? $base : mb_substr($base, 0, 120).'.'.$file->extension;

        return $this->files->disk($file->disk)->response($file->path, $name, [
            'Content-Type' => $file->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], $inline ? 'inline' : 'attachment');
    }

    /** @return array<string, int> */
    public function dashboard(User $user): array
    {
        $count = fn (Builder $query, ReferralStatus ...$statuses) => (clone $query)
            ->whereIn('status', array_map(fn (ReferralStatus $s) => $s->value, $statuses))->count();
        $received = $this->received($user);
        $sent = $this->sent($user);

        return [
            'received_pending' => $count($received, ReferralStatus::Pending),
            'received_accepted' => $count($received, ReferralStatus::Accepted),
            'received_total' => (clone $received)->count(),
            'sent_pending' => $count($sent, ReferralStatus::Pending),
            'sent_accepted' => $count($sent, ReferralStatus::Accepted),
            'sent_rejected' => $count($sent, ReferralStatus::Rejected),
            'sent_total' => (clone $sent)->count(),
            'completed' => $count($received, ReferralStatus::Completed) + $count($sent, ReferralStatus::Completed),
        ];
    }

    /**
     * @param  array<int, ReferralStatus>  $from
     */
    private function close(CaseReferral $referral, array $from, ReferralStatus $to): void
    {
        $changed = CaseReferral::query()->whereKey($referral->id)
            ->whereIn('status', array_map(fn (ReferralStatus $s) => $s->value, $from))
            ->update(['status' => $to->value, 'closed_at' => now(), 'dedupe_key' => null, 'updated_at' => now()]);
        if ($changed === 0) {
            ApiAbort::with(__('network.errors.referral_not_open'), 'referral_not_open', 409);
        }
        $referral->refresh();
    }

    private function editableBySender(User $user, string $uuid): CaseReferral
    {
        $referral = $this->sent($user)->where('uuid', $uuid)->firstOrFail();
        if (! $referral->status->isOpen()) {
            ApiAbort::with(__('network.errors.referral_not_open'), 'referral_not_open', 409);
        }

        return $referral;
    }

    private function ensureRoom(CaseReferral $referral, int $adding): void
    {
        $max = (int) config('legalworkspace.network.referral_max_files', 10);
        if ($referral->files()->whereNull('removed_at')->count() + $adding > $max) {
            throw ValidationException::withMessages(['file' => __('network.errors.too_many_files', ['count' => $max])]);
        }
    }

    /**
     * The case documents the sender may hand over: theirs to open, theirs to share, not restricted, of this case.
     *
     * @param  array<int, mixed>  $uuids
     * @return Collection<int, Document>
     */
    private function caseDocuments(PracticeContext $context, LegalCase $case, array $uuids)
    {
        $uuids = array_values(array_unique(array_map('strval', $uuids)));
        if ($uuids === []) {
            return collect();
        }
        $this->practice->authorize($context, ChamberPermission::ShareDocuments);
        $documents = $this->documents->documents($context)->with('currentVersion')
            ->where('documents.case_id', $case->id)->whereNull('documents.archived_at')
            ->whereIn('documents.uuid', $uuids)->get();
        if ($documents->count() !== count($uuids)) {
            throw ValidationException::withMessages(['documents' => __('network.errors.document_unavailable')]);
        }
        if ($documents->contains(fn (Document $d) => $d->access_level === DocumentAccessLevel::Restricted || $d->currentVersion === null)) {
            throw ValidationException::withMessages(['documents' => __('network.errors.document_restricted')]);
        }

        return $documents;
    }

    private function copyDocument(CaseReferral $referral, Document $document, User $actor): CaseReferralFile
    {
        $version = $document->currentVersion;
        $disk = (string) config('legalworkspace.documents.disk', 'documents');
        $path = $this->path($referral, (string) $version->extension);
        $stream = $this->files->disk($version->disk)->readStream($version->path);
        $this->files->disk($disk)->writeStream($path, $stream);
        if (is_resource($stream)) {
            fclose($stream);
        }

        return $this->record($referral, $actor, [
            'source_document_id' => $document->id,
            'title' => mb_substr((string) $document->title, 0, 200),
            'disk' => $disk,
            'path' => $path,
            'extension' => (string) $version->extension,
            'mime_type' => (string) $version->mime_type,
            'size_bytes' => (int) $version->size_bytes,
            'checksum' => (string) $version->checksum_sha256,
        ], 'case_document');
    }

    private function storeUpload(CaseReferral $referral, UploadedFile $upload, User $actor, ?string $title = null): CaseReferralFile
    {
        $disk = (string) config('legalworkspace.documents.disk', 'documents');
        $extension = mb_strtolower($upload->getClientOriginalExtension());
        $path = $this->path($referral, $extension);
        $this->files->disk($disk)->putFileAs(dirname($path), $upload, basename($path));
        $name = trim((string) ($title ?: pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME))) ?: 'Document';

        return $this->record($referral, $actor, [
            'source_document_id' => null,
            'title' => mb_substr($name, 0, 200),
            'disk' => $disk,
            'path' => $path,
            'extension' => $extension,
            'mime_type' => (string) $upload->getMimeType(),
            'size_bytes' => (int) $upload->getSize(),
            'checksum' => (string) hash_file('sha256', $upload->getRealPath()),
        ], 'upload');
    }

    /** @param  array<string, mixed>  $attributes */
    private function record(CaseReferral $referral, User $actor, array $attributes, string $origin): CaseReferralFile
    {
        $file = new CaseReferralFile;
        $file->forceFill([...$attributes, 'referral_id' => $referral->id, 'added_by' => $actor->id])->save();
        $this->event($referral, $actor, ReferralEventType::FileAdded, ['file' => $file->uuid, 'origin' => $origin]);

        return $file;
    }

    /** Generated path: never the uploaded file name. */
    private function path(CaseReferral $referral, string $extension): string
    {
        return 'referrals/'.$referral->uuid.'/'.Str::uuid()->toString().'.'.$extension;
    }

    /** @param  array<string, mixed>  $properties */
    private function event(CaseReferral $referral, ?User $actor, ReferralEventType $type, array $properties = []): void
    {
        $referral->events()->create(['type' => $type, 'properties' => $properties === [] ? null : $properties])
            ->forceFill(['actor_id' => $actor?->id])->save();
    }
}

<?php

namespace App\Services\People;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\VerificationDocumentKind;
use App\Enums\VerificationRequestStatus;
use App\Models\AdvocateProfile;
use App\Models\AdvocateVerificationDocument;
use App\Models\AdvocateVerificationRequest;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminNotices;
use App\Support\Api\ApiAbort;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Manual advocate verification (Phase 16, D6). The advocate submits their roll details with documents; an admin with
 * `verification.approve` approves, rejects, asks for more documents or later requires re-verification. There is no automatic
 * Bar Council check: every payload says `method: "manual"`. The only place that changes `advocate_profiles.verification_status`
 * for verification (pending while a request is open, verified on approval, unverified otherwise); the verified badge still
 * comes only from that column. Files live on the private verification disk and are streamed after the access check.
 */
class AdvocateVerification
{
    public function __construct(
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    public function latest(User $advocate): ?AdvocateVerificationRequest
    {
        return AdvocateVerificationRequest::query()->with('documents')->where('user_id', $advocate->id)->latest('id')->first();
    }

    public function open(User $advocate): ?AdvocateVerificationRequest
    {
        return AdvocateVerificationRequest::query()->with('documents')->where('user_id', $advocate->id)
            ->whereIn('status', VerificationRequestStatus::open())->latest('id')->first();
    }

    /**
     * @param  array{bar_council: string, enrollment_number: string, enrollment_date?: ?string, name_on_roll: string, note?: ?string}  $data
     * @param  list<array{file: UploadedFile, kind: string}>  $documents
     */
    public function submit(User $advocate, array $data, array $documents): AdvocateVerificationRequest
    {
        if ($this->profile($advocate)->verification_status === AdvocateVerificationStatus::Verified) {
            ApiAbort::with(__('admin_people.errors.already_verified'), 'already_verified', 409);
        }
        if ($this->open($advocate) !== null) {
            ApiAbort::with(__('admin_people.errors.verification_open'), 'verification_open', 409);
        }
        $this->ensureRoom(0, count($documents));

        $stored = [];
        try {
            return DB::transaction(function () use ($advocate, $data, $documents, &$stored) {
                $request = AdvocateVerificationRequest::query()->create([
                    'user_id' => $advocate->id,
                    'bar_council' => trim($data['bar_council']),
                    'enrollment_number' => trim($data['enrollment_number']),
                    'enrollment_date' => $data['enrollment_date'] ?? null,
                    'name_on_roll' => trim($data['name_on_roll']),
                    'note' => $data['note'] ?? null,
                    'status' => VerificationRequestStatus::Submitted,
                    'submitted_at' => now(),
                ]);
                foreach ($documents as $document) {
                    $stored[] = $this->store($request, $document['file'], VerificationDocumentKind::from($document['kind']));
                }
                $this->setProfileStatus($advocate, AdvocateVerificationStatus::Pending);

                return $request->load('documents');
            });
        } catch (Throwable $e) {
            $this->discard($stored);
            throw $e;
        }
    }

    /**
     * Documents added after the reviewer asked for more; the request goes back to the queue.
     *
     * @param  list<array{file: UploadedFile, kind: string}>  $documents
     */
    public function addDocuments(AdvocateVerificationRequest $request, array $documents, ?string $note): AdvocateVerificationRequest
    {
        if ($request->status !== VerificationRequestStatus::NeedsInfo) {
            ApiAbort::with(__('admin_people.errors.not_awaiting_info'), 'not_awaiting_info', 409);
        }
        $this->ensureRoom($request->documents()->count(), count($documents));

        $stored = [];
        try {
            return DB::transaction(function () use ($request, $documents, $note, &$stored) {
                foreach ($documents as $document) {
                    $stored[] = $this->store($request, $document['file'], VerificationDocumentKind::from($document['kind']));
                }
                $request->forceFill(array_filter([
                    'status' => VerificationRequestStatus::Submitted,
                    'note' => $note !== null && trim($note) !== '' ? $note : null,
                ], fn ($v) => $v !== null))->save();

                return $request->load('documents');
            });
        } catch (Throwable $e) {
            $this->discard($stored);
            throw $e;
        }
    }

    public function cancel(AdvocateVerificationRequest $request): AdvocateVerificationRequest
    {
        $this->ensureOpen($request);
        DB::transaction(function () use ($request) {
            $request->forceFill(['status' => VerificationRequestStatus::Cancelled, 'cancelled_at' => now()])->save();
            $this->setProfileStatus($request->user, AdvocateVerificationStatus::Unverified);
        });

        return $request->load('documents');
    }

    public function approve(AdvocateVerificationRequest $request, User $actor, ?string $note, ?string $enrollmentNumber, ?string $barCouncil): AdvocateVerificationRequest
    {
        $this->ensureDecidable($request, $actor);
        $enrollment = trim((string) ($enrollmentNumber ?: $request->enrollment_number));
        $council = trim((string) ($barCouncil ?: $request->bar_council));
        $profile = $this->profile($request->user);
        $before = ['status' => $request->status->value, 'verification_status' => $profile->verification_status->value,
            'enrollment_number' => $profile->enrollment_number, 'bar_council' => $profile->bar_council];

        DB::transaction(function () use ($request, $actor, $note, $enrollment, $council, $profile) {
            $request->forceFill([
                'status' => VerificationRequestStatus::Approved, 'decision_reason' => $note,
                'decided_by' => $actor->id, 'decided_at' => now(), 'enrollment_number' => $enrollment, 'bar_council' => $council,
            ])->save();
            $profile->forceFill([
                'verification_status' => AdvocateVerificationStatus::Verified,
                'enrollment_number' => $enrollment,
                'bar_council' => $council,
            ])->save();
        });
        $this->audit->record('verification.approve', 'verification', $this->target($request), $before,
            ['status' => 'approved', 'verification_status' => 'verified', 'enrollment_number' => $enrollment, 'bar_council' => $council, 'method' => 'manual'],
            $note, actor: $actor);
        $this->notify($request, 'approved');

        return $request;
    }

    public function reject(AdvocateVerificationRequest $request, User $actor, string $reason): AdvocateVerificationRequest
    {
        $this->ensureDecidable($request, $actor);
        $before = ['status' => $request->status->value];
        DB::transaction(function () use ($request, $actor, $reason) {
            $request->forceFill([
                'status' => VerificationRequestStatus::Rejected, 'decision_reason' => $reason,
                'decided_by' => $actor->id, 'decided_at' => now(),
            ])->save();
            $this->setProfileStatus($request->user, AdvocateVerificationStatus::Unverified);
        });
        $this->audit->record('verification.reject', 'verification', $this->target($request), $before,
            ['status' => 'rejected', 'verification_status' => 'unverified'], $reason, actor: $actor);
        $this->notify($request, 'rejected');

        return $request;
    }

    public function requestInfo(AdvocateVerificationRequest $request, User $actor, string $message): AdvocateVerificationRequest
    {
        $this->ensureDecidable($request, $actor);
        $before = ['status' => $request->status->value];
        $request->forceFill([
            'status' => VerificationRequestStatus::NeedsInfo, 'info_request' => $message, 'info_requested_at' => now(),
        ])->save();
        $this->audit->record('verification.request_info', 'verification', $this->target($request), $before,
            ['status' => 'needs_info', 'message' => $message], $message, actor: $actor);
        $this->notify($request, 'info_requested');

        return $request;
    }

    /** Withdraws an approved verification (status back to unverified); the advocate can submit a new request. */
    public function requireReverification(User $advocate, User $actor, string $reason): void
    {
        if ($advocate->id === $actor->id) {
            ApiAbort::with(__('admin_people.errors.not_yourself'), 'not_yourself', 403);
        }
        $profile = $this->profile($advocate);
        if ($profile->verification_status !== AdvocateVerificationStatus::Verified) {
            ApiAbort::with(__('admin_people.errors.not_verified'), 'not_verified', 409);
        }
        DB::transaction(function () use ($advocate, $actor, $reason, $profile) {
            $profile->forceFill(['verification_status' => AdvocateVerificationStatus::Unverified])->save();
            AdvocateVerificationRequest::query()->where('user_id', $advocate->id)
                ->where('status', VerificationRequestStatus::Approved->value)->whereNull('reverification_at')
                ->update(['reverification_reason' => $reason, 'reverification_by' => $actor->id, 'reverification_at' => now()]);
        });
        $this->audit->record('verification.require_reverification', 'verification', ['type' => 'advocate', 'uuid' => (string) $advocate->uuid],
            ['verification_status' => 'verified'], ['verification_status' => 'unverified'], $reason, actor: $actor);
        $this->notices->send($advocate, 'verification.reverification_required', [],
            "verification:{$advocate->id}:reverify:".now()->getTimestamp(), ['type' => 'verification']);
    }

    /** Streams a document (the caller has checked access): private, no-store, nosniff. */
    public function response(AdvocateVerificationDocument $document): StreamedResponse
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N}\p{M} ._()-]+/u', '', $document->original_name));
        $name = $name === '' ? 'document.'.$document->extension : mb_substr($name, 0, 150);

        return $this->disk($document->disk)->response($document->path, $name, [
            'Content-Type' => $document->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], 'inline');
    }

    public function profile(User $advocate): AdvocateProfile
    {
        return $advocate->advocateProfile()->firstOrCreate([]);
    }

    private function setProfileStatus(User $advocate, AdvocateVerificationStatus $status): void
    {
        $this->profile($advocate)->forceFill(['verification_status' => $status])->save();
    }

    private function store(AdvocateVerificationRequest $request, UploadedFile $file, VerificationDocumentKind $kind): AdvocateVerificationDocument
    {
        $diskName = (string) config('legalworkspace.people.verification.disk', 'verification');
        $extension = mb_strtolower($file->getClientOriginalExtension());
        $uuid = (string) Str::uuid();
        $path = sprintf('%s/%s/%s.%s', $request->user->uuid, $request->uuid, $uuid, $extension);
        $local = (string) $file->getRealPath();

        $stream = fopen($local, 'rb');
        try {
            $this->disk($diskName)->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return AdvocateVerificationDocument::query()->forceCreate([
            'uuid' => $uuid,
            'request_id' => $request->id,
            'user_id' => $request->user_id,
            'kind' => $kind,
            'disk' => $diskName,
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => (string) $file->getMimeType(),
            'extension' => $extension,
            'size_bytes' => (int) filesize($local),
            'checksum_sha256' => (string) hash_file('sha256', $local),
        ]);
    }

    /** @param list<AdvocateVerificationDocument> $documents */
    private function discard(array $documents): void
    {
        foreach ($documents as $document) {
            try {
                $this->disk($document->disk)->delete($document->path);
            } catch (Throwable) {
                // The row was rolled back; an orphaned file holds no reference and is harmless.
            }
        }
    }

    private function disk(string $name): Filesystem
    {
        return Storage::disk($name);
    }

    private function ensureRoom(int $existing, int $adding): void
    {
        $max = max(1, (int) config('legalworkspace.people.verification.max_documents', 5));
        if ($existing + $adding > $max) {
            ApiAbort::with(__('admin_people.errors.too_many_documents', ['max' => $max]), 'too_many_documents', 422);
        }
    }

    private function ensureOpen(AdvocateVerificationRequest $request): void
    {
        if (! $request->isOpen()) {
            ApiAbort::with(__('admin_people.errors.verification_closed'), 'verification_closed', 409);
        }
    }

    private function ensureDecidable(AdvocateVerificationRequest $request, User $actor): void
    {
        if ($request->user_id === $actor->id) {
            ApiAbort::with(__('admin_people.errors.not_yourself'), 'not_yourself', 403);
        }
        $this->ensureOpen($request);
    }

    /** @return array{type: string, uuid: string} */
    private function target(AdvocateVerificationRequest $request): array
    {
        return ['type' => 'verification_request', 'uuid' => (string) $request->uuid];
    }

    private function notify(AdvocateVerificationRequest $request, string $event): void
    {
        $this->notices->send($request->user, "verification.{$event}", [], "verification:{$request->id}:{$event}:".now()->getTimestamp(),
            ['type' => 'verification', 'request' => (string) $request->uuid]);
    }
}

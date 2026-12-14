<?php

namespace App\Services\Ai\Legal;

use App\Enums\AdminPermission;
use App\Enums\AdminStatus;
use App\Models\AdminImportPreview;
use App\Models\LegalImportRun;
use App\Models\LegalSource;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminNotices;
use App\Services\Ai\Legal\Import\LegalImports;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Publication workflow of the legal reference library (Phase 16, D8). Entries are `draft`, `published` or `archived`;
 * only published entries are used by retrieval, citation checks and the provision guard (LegalLibrary,
 * LegalLibraryIndex) and shown to advocates. An admin without `legal.approve` creates drafts; someone with
 * `legal.approve` publishes, archives or brings back. Archived entries are hidden, never deleted.
 *
 * Bulk imports can be previewed first: the existing JSON format is checked row by row with the importer's own rules and
 * matching (new / update / duplicate / invalid) and stored server-side; nothing is written until the same admin
 * commits the preview before it expires. Content is never invented here: the preview only classifies what was uploaded,
 * and the importer's rules (source link required, link-only never verifies, verified only for checked text) still apply.
 */
class LegalLibraryWorkflow
{
    public const NEW = 'new';

    public const UPDATE = 'update';

    public const DUPLICATE = 'duplicate';

    public const INVALID = 'invalid';

    private const INDIA_CODE_HOSTS = ['indiacode.gov.in', 'indiacode.nic.in'];

    public function __construct(
        private readonly LegalLibraryImporter $importer,
        private readonly LegalImports $imports,
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    public function canApprove(User $user): bool
    {
        return $this->access->can($user, AdminPermission::LegalApprove);
    }

    /**
     * Publication status for entries an admin creates now: drafts, unless the admin holds `legal.approve` and does not
     * ask for drafts. Asking to publish without `legal.approve` is refused.
     */
    public function publicationFor(User $user, ?bool $publish): string
    {
        $approver = $this->canApprove($user);
        if ($publish === true && ! $approver) {
            $this->denied(AdminPermission::LegalApprove);
        }

        return ($publish ?? $approver) && $approver ? LegalSource::PUBLICATION_PUBLISHED : LegalSource::PUBLICATION_DRAFT;
    }

    /**
     * An import that would change the content of a published entry goes live at once: it needs `legal.approve`.
     *
     * @param  list<array<string, mixed>>  $rows  classified rows (see classify())
     */
    public function ensureMayUpdate(User $user, array $rows): void
    {
        foreach ($rows as $row) {
            if ($row['outcome'] === self::UPDATE && ($row['entry']['publication_status'] ?? null) === LegalSource::PUBLICATION_PUBLISHED
                && ! $this->canApprove($user)) {
                $this->denied(AdminPermission::LegalApprove);
            }
        }
    }

    public function publish(User $by, LegalSource $source): LegalSource
    {
        if ($source->publication_status === LegalSource::PUBLICATION_PUBLISHED) {
            ApiAbort::with(__('admin_legal.errors.already_published'), 'already_published', 409);
        }
        $before = $source->publication_status;
        $source->forceFill([
            'publication_status' => LegalSource::PUBLICATION_PUBLISHED, 'published_at' => now(), 'published_by' => $by->id, 'archived_at' => null,
        ])->save();
        $this->audit->record('legal.entry.published', 'legal', ['type' => 'legal_source', 'uuid' => $source->uuid],
            ['publication_status' => $before], ['publication_status' => LegalSource::PUBLICATION_PUBLISHED, 'title' => $source->title]);

        $creator = $source->created_by !== null ? User::query()->find($source->created_by) : null;
        if ($creator !== null && $creator->id !== $by->id && $this->access->for($creator) !== null) {
            $this->notices->send($creator, 'legal_library.published', ['title' => $source->title],
                "legal:published:{$source->id}:{$source->version}", ['type' => 'legal_source', 'source' => (string) $source->uuid]);
        }

        return $source;
    }

    public function archive(User $by, LegalSource $source, string $reason): LegalSource
    {
        if ($source->publication_status === LegalSource::PUBLICATION_ARCHIVED) {
            ApiAbort::with(__('admin_legal.errors.already_archived'), 'already_archived', 409);
        }
        $before = $source->publication_status;
        $source->forceFill(['publication_status' => LegalSource::PUBLICATION_ARCHIVED, 'archived_at' => now()])->save();
        $this->audit->record('legal.entry.archived', 'legal', ['type' => 'legal_source', 'uuid' => $source->uuid],
            ['publication_status' => $before], ['publication_status' => LegalSource::PUBLICATION_ARCHIVED, 'title' => $source->title], $reason);

        return $source;
    }

    /**
     * Admin-maintained details: Hindi title and summary, category. They never change the imported text or its checks.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDetails(LegalSource $source, array $data): LegalSource
    {
        $fields = array_intersect_key($data, array_flip(['title_hi', 'summary_hi', 'category']));
        $fields = array_map(fn ($v) => is_string($v) ? (trim($v) !== '' ? trim($v) : null) : $v, $fields);
        $before = $source->only(array_keys($fields));
        $source->forceFill($fields)->save();
        $this->audit->record('legal.entry.updated', 'legal', ['type' => 'legal_source', 'uuid' => $source->uuid], $before, $fields);

        return $source;
    }

    /**
     * Classifies every row of an admin JSON import (the format of POST admin/ai/library) without writing anything.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function classify(array $payload): array
    {
        $sources = LegalLibraryImporter::sourcesOf($payload);
        if (! is_array($sources) || ! array_is_list($sources) || $sources === []) {
            ApiAbort::with(__('admin_legal.errors.empty_import'), 'validation_failed', 422);
        }
        if (count($sources) > LegalLibraryImporter::MAX_SOURCES) {
            ApiAbort::with(__('admin_legal.errors.too_many_rows', ['max' => LegalLibraryImporter::MAX_SOURCES]), 'validation_failed', 422);
        }

        $rows = [];
        $seen = [];
        foreach ($sources as $i => $source) {
            $row = [
                'row' => $i + 1,
                'kind' => is_array($source) && is_string($source['kind'] ?? null) ? $source['kind'] : null,
                'title' => is_array($source) && is_string($source['title'] ?? null) ? mb_substr(trim($source['title']), 0, 250) : null,
                'outcome' => self::INVALID,
                'reasons' => [],
                'entry' => null,
            ];
            $errors = $this->importer->errorsFor($source);
            if ($errors === [] && $this->indiaCodeText($source)) {
                $errors[] = __('admin_legal.errors.india_code_text');
                $row['reason_codes'] = ['india_code_text_not_permitted'];
            }
            if ($errors !== []) {
                $rows[] = [...$row, 'reasons' => $errors, 'reason_codes' => $row['reason_codes'] ?? ['invalid']];

                continue;
            }

            $plan = $this->importer->plan($source);
            $entry = $plan['existing'] === null ? null : [
                'uuid' => $plan['existing']->uuid, 'title' => $plan['existing']->title, 'version' => (int) $plan['existing']->version,
                'publication_status' => $plan['existing']->publication_status, 'text_status' => $plan['existing']->text_status,
            ];
            if (isset($seen[$plan['identity']])) {
                $rows[] = [...$row, 'outcome' => self::DUPLICATE, 'reasons' => [__('admin_legal.preview.repeated_in_file', ['row' => $seen[$plan['identity']]])],
                    'reason_codes' => ['repeated_in_file'], 'entry' => $entry];

                continue;
            }
            $seen[$plan['identity']] = $i + 1;
            $rows[] = match ($plan['outcome']) {
                LegalLibraryImporter::UNCHANGED => [...$row, 'outcome' => self::DUPLICATE, 'reasons' => [__('admin_legal.preview.same_as_existing')],
                    'reason_codes' => ['same_as_existing'], 'entry' => $entry],
                LegalLibraryImporter::UPDATED => [...$row, 'outcome' => self::UPDATE, 'reason_codes' => [], 'entry' => $entry],
                default => [...$row, 'outcome' => self::NEW, 'reason_codes' => []],
            };
        }

        return $rows;
    }

    /**
     * Stores a preview of the import for its commit.
     *
     * @param  array<string, mixed>  $payload
     */
    public function preview(User $admin, array $payload): AdminImportPreview
    {
        $rows = $this->classify($payload);
        $sources = LegalLibraryImporter::sourcesOf($payload);
        $writable = [];
        foreach ($rows as $row) {
            if (in_array($row['outcome'], [self::NEW, self::UPDATE], true)) {
                $writable[] = $sources[$row['row'] - 1];
            }
        }

        $preview = AdminImportPreview::query()->create([
            'kind' => AdminImportPreview::KIND_LEGAL_LIBRARY,
            'admin_user_id' => $admin->id,
            'rows' => $writable,
            'summary' => ['counts' => $this->counts($rows), 'rows' => $rows],
            'expires_at' => now()->addMinutes(max(1, (int) config('legalworkspace.community_admin.import_preview_minutes', 60))),
        ]);
        $this->audit->record('legal.import.previewed', 'legal', ['type' => 'import_preview', 'uuid' => $preview->uuid], null, $this->counts($rows));

        return $preview;
    }

    /**
     * Writes the previewed rows (new and update; duplicates and invalid rows are left out). The rows are classified again,
     * so a change made since the preview is seen; publication follows publicationFor().
     *
     * @return array{run: LegalImportRun, result: array<string, mixed>, publication: string}
     */
    public function commit(User $admin, AdminImportPreview $preview, ?bool $publish): array
    {
        $this->ensureOpen($preview, AdminImportPreview::KIND_LEGAL_LIBRARY);
        $rows = (array) $preview->rows;
        if ($rows === []) {
            ApiAbort::with(__('admin_legal.errors.nothing_to_import'), 'nothing_to_import', 422);
        }
        $fresh = $this->classify(['sources' => $rows]);
        $this->ensureMayUpdate($admin, $fresh);
        $writable = [];
        foreach ($fresh as $row) {
            if (in_array($row['outcome'], [self::NEW, self::UPDATE], true)) {
                $writable[] = $rows[$row['row'] - 1];
            }
        }
        if ($writable === []) {
            ApiAbort::with(__('admin_legal.errors.nothing_to_import'), 'nothing_to_import', 422);
        }
        $publication = $this->publicationFor($admin, $publish);

        $outcome = DB::transaction(function () use ($admin, $preview, $writable, $publication) {
            $locked = AdminImportPreview::query()->whereKey($preview->id)->lockForUpdate()->first();
            if ($locked?->committed_at !== null) {
                ApiAbort::with(__('admin_legal.errors.preview_committed'), 'preview_committed', 409);
            }
            $outcome = $this->imports->importPayload(['sources' => $writable], $admin, LegalImportRun::TYPE_FILE, $publication);
            $preview->forceFill(['committed_at' => now(), 'result' => [
                'created' => $outcome['result']['created'], 'updated' => $outcome['result']['updated'],
                'unchanged' => $outcome['result']['unchanged'], 'publication' => $publication,
            ]])->save();

            return $outcome;
        });

        $this->audit->record('legal.import.committed', 'legal', ['type' => 'import_preview', 'uuid' => $preview->uuid], null, [
            'created' => $outcome['result']['created'], 'updated' => $outcome['result']['updated'], 'publication' => $publication,
        ]);
        if ($publication === LegalSource::PUBLICATION_DRAFT && $outcome['result']['created'] > 0) {
            $this->tellApprovers($admin, $outcome['result']['created'], $outcome['run']);
        }

        return [...$outcome, 'publication' => $publication];
    }

    /** Admins with `legal.approve` hear that drafts wait for them (not the admin who made them). */
    public function tellApprovers(User $by, int $count, LegalImportRun $run): void
    {
        PlatformAdmin::query()->with(['role', 'user'])->where('status', AdminStatus::Active->value)->get()
            ->filter(fn (PlatformAdmin $a) => $a->user !== null && $a->user_id !== $by->id
                && ($a->isOwner() || in_array(AdminPermission::LegalApprove->value, $a->role?->permissionList() ?? [], true)))
            ->each(fn (PlatformAdmin $a) => $this->notices->send($a->user, 'legal_library.drafts_waiting', ['count' => (string) $count],
                "legal:drafts:{$run->id}:{$a->user_id}", ['type' => 'legal_library']));
    }

    public function ensureOpen(AdminImportPreview $preview, string $kind): void
    {
        if ($preview->kind !== $kind) {
            ApiAbort::with(__('api.not_found'), 'not_found', 404);
        }
        if ($preview->committed_at !== null) {
            ApiAbort::with(__('admin_legal.errors.preview_committed'), 'preview_committed', 409);
        }
        if ($preview->expired()) {
            ApiAbort::with(__('admin_legal.errors.preview_expired'), 'preview_expired', 410);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, int>
     */
    public function counts(array $rows): array
    {
        $counts = ['total' => count($rows), self::NEW => 0, self::UPDATE => 0, self::DUPLICATE => 0, self::INVALID => 0];
        foreach ($rows as $row) {
            $counts[$row['outcome']]++;
        }

        return $counts;
    }

    /** Act text whose source is India Code: not imported without the owner's written permission. */
    private function indiaCodeText(mixed $source): bool
    {
        if (! is_array($source) || ($source['kind'] ?? null) !== LegalSource::KIND_ACT
            || ($source['text_status'] ?? LegalSource::TEXT_IMPORTED) !== LegalSource::TEXT_IMPORTED
            || config('legalworkspace.community_admin.india_code_text_permitted', false)) {
            return false;
        }
        $host = mb_strtolower((string) parse_url((string) ($source['source_url'] ?? ''), PHP_URL_HOST));
        foreach (self::INDIA_CODE_HOSTS as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.'.$blocked)) {
                return true;
            }
        }

        return false;
    }

    private function denied(AdminPermission $permission): never
    {
        ApiAbort::with(__('admin.errors.permission_denied'), 'permission_denied', 403, ['permission' => $permission->value]);
    }
}

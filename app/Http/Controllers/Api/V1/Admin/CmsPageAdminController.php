<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\CmsPageKey;
use App\Http\Controllers\Controller;
use App\Models\CmsPageVersion;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminSession;
use App\Services\Cms\CmsPages;
use App\Services\Cms\CmsPayloads;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * CMS pages in the Super Admin console (Phase 16, D10): overview (published version and draft per page), version history, a
 * version's content, draft editing, preview, publishing (`cms.approve`; privacy and terms also need a fresh re-authentication),
 * discarding a draft and copying an old version into a new draft. Audited with keys, versions and uuids (no page text).
 */
class CmsPageAdminController extends Controller
{
    public function __construct(
        private readonly CmsPages $pages,
        private readonly CmsPayloads $payloads,
        private readonly AdminAudit $audit,
        private readonly AdminSession $session,
    ) {}

    /** GET /api/v1/admin/cms/pages */
    public function index(): JsonResponse
    {
        $items = $this->pages->overview()->map(fn (array $row, string $key) => [
            'key' => $key,
            'is_policy' => CmsPageKey::from($key)->isPolicy(),
            'published' => $row['published'] === null ? null : $this->payloads->summary($row['published']),
            'draft' => $row['draft'] === null ? null : $this->payloads->summary($row['draft']),
            'versions' => $row['versions'],
        ])->values()->all();

        return ApiResponse::success(['items' => $items]);
    }

    /** GET /api/v1/admin/cms/pages/{key} — the page's current versions and its full history (newest first, no bodies). */
    public function show(string $key): JsonResponse
    {
        $page = CmsPageKey::from($key);
        $versions = CmsPageVersion::query()->with(['creator', 'editor', 'publisher'])->where('page_key', $page->value)
            ->orderByDesc('version')->get();
        $published = $versions->first(fn (CmsPageVersion $v) => $v->status->value === 'published');
        $draft = $versions->first(fn (CmsPageVersion $v) => $v->status->value === 'draft');

        return ApiResponse::success([
            'key' => $page->value,
            'is_policy' => $page->isPolicy(),
            'published' => $published === null ? null : $this->payloads->full($published),
            'draft' => $draft === null ? null : $this->payloads->full($draft),
            'versions' => $versions->map(fn (CmsPageVersion $v) => $this->payloads->summary($v))->all(),
        ]);
    }

    /** GET /api/v1/admin/cms/versions/{version} — one version with both bodies. */
    public function version(string $version): JsonResponse
    {
        return ApiResponse::success($this->payloads->full($this->findVersion($version)));
    }

    /** PUT /api/v1/admin/cms/pages/{key}/draft {title_en, title_hi?, body_en, body_hi?, change_note?} — create or edit the draft. */
    public function saveDraft(Request $request, string $key): JsonResponse
    {
        $page = CmsPageKey::from($key);
        $max = (int) config('legalworkspace.content.cms.max_body');
        $data = $request->validate([
            'title_en' => ['required', 'string', 'min:2', 'max:200'],
            'title_hi' => ['nullable', 'string', 'max:200'],
            'body_en' => ['required', 'string', 'min:2', 'max:'.$max],
            'body_hi' => ['nullable', 'string', 'max:'.$max],
            'change_note' => ['nullable', 'string', 'max:500'],
        ]);
        $existing = $this->pages->draft($page);
        $draft = $this->pages->saveDraft($page, $data, $request->user());
        $this->audit->record($existing === null ? 'cms.draft_create' : 'cms.draft_update', 'cms', ['type' => 'cms_page_version', 'uuid' => $draft->uuid],
            null, ['key' => $page->value, 'version' => $draft->version, 'change_note' => $draft->change_note]);

        return ApiResponse::success($this->payloads->full($draft->load(['creator', 'editor', 'publisher'])), __('cms.messages.draft_saved'), $existing === null ? 201 : 200);
    }

    /** DELETE /api/v1/admin/cms/pages/{key}/draft — the draft is archived (kept in the history), never deleted. */
    public function discardDraft(string $key): JsonResponse
    {
        $page = CmsPageKey::from($key);
        try {
            $draft = $this->pages->discardDraft($page);
        } catch (RuntimeException) {
            return ApiResponse::error(__('cms.errors.no_draft'), 'cms_no_draft', 409);
        }
        $this->audit->record('cms.draft_discard', 'cms', ['type' => 'cms_page_version', 'uuid' => $draft->uuid], null,
            ['key' => $page->value, 'version' => $draft->version]);

        return ApiResponse::success(null, __('cms.messages.draft_discarded'));
    }

    /** GET /api/v1/admin/cms/pages/{key}/preview?version=<uuid> — the public payload of the draft (or a version) in both languages. */
    public function preview(Request $request, string $key): JsonResponse
    {
        $page = CmsPageKey::from($key);
        $data = $request->validate(['version' => ['nullable', 'uuid']]);
        $version = isset($data['version'])
            ? CmsPageVersion::query()->where('page_key', $page->value)->where('uuid', $data['version'])->firstOrFail()
            : ($this->pages->draft($page) ?? $this->pages->published($page));
        if ($version === null) {
            return ApiResponse::error(__('cms.errors.no_content'), 'cms_no_content', 404);
        }

        return ApiResponse::success([
            'uuid' => $version->uuid,
            'status' => $version->status->value,
            'locales' => ['en' => $this->payloads->forPublic($version, 'en'), 'hi' => $this->payloads->forPublic($version, 'hi')],
        ]);
    }

    /** POST /api/v1/admin/cms/pages/{key}/publish {change_note?} — the draft becomes the published version. */
    public function publish(Request $request, string $key): JsonResponse
    {
        $page = CmsPageKey::from($key);
        $data = $request->validate(['change_note' => ['nullable', 'string', 'max:500']]);
        if ($page->isPolicy() && ! $this->session->recentlyReauthenticated($request)) {
            return ApiResponse::error(__('admin.errors.reauth_required'), 'reauth_required', 403);
        }
        try {
            [$published, $previous] = $this->pages->publish($page, $request->user(), $data['change_note'] ?? null);
        } catch (RuntimeException) {
            return ApiResponse::error(__('cms.errors.no_draft'), 'cms_no_draft', 409);
        }
        $this->audit->record('cms.publish', 'cms', ['type' => 'cms_page_version', 'uuid' => $published->uuid],
            $previous === null ? null : ['key' => $page->value, 'version' => $previous->version, 'uuid' => $previous->uuid],
            ['key' => $page->value, 'version' => $published->version, 'change_note' => $published->change_note]);

        return ApiResponse::success($this->payloads->full($published->load(['creator', 'editor', 'publisher'])), __('cms.messages.published'));
    }

    /** POST /api/v1/admin/cms/versions/{version}/copy — a new draft with that version's content (409 when a draft exists). */
    public function copy(Request $request, string $version): JsonResponse
    {
        $from = $this->findVersion($version);
        try {
            $draft = $this->pages->copy($from, $request->user());
        } catch (RuntimeException) {
            return ApiResponse::error(__('cms.errors.draft_exists'), 'cms_draft_exists', 409);
        }
        $this->audit->record('cms.copy', 'cms', ['type' => 'cms_page_version', 'uuid' => $draft->uuid], null,
            ['key' => $draft->page_key->value, 'version' => $draft->version, 'copied_from' => $from->version]);

        return ApiResponse::success($this->payloads->full($draft->load(['creator', 'editor', 'publisher'])), __('cms.messages.copied'), 201);
    }

    private function findVersion(string $uuid): CmsPageVersion
    {
        return CmsPageVersion::query()->with(['creator', 'editor', 'publisher'])->where('uuid', $uuid)->firstOrFail();
    }
}

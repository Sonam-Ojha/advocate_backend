<?php

namespace App\Services\Cms;

use App\Enums\CmsPageKey;
use App\Enums\CmsPageStatus;
use App\Models\CmsPageVersion;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Versioned CMS pages (Phase 16, D10): the only writer of `cms_page_versions`. Each page has at most one draft and one
 * published version. Publishing (by an admin with `cms.approve`; policies also need a fresh re-authentication, checked by the
 * controller) makes the draft the published version and archives the previous one; nothing is ever published automatically.
 * Discarding a draft archives it; versions are never deleted. Content is Markdown-style plain text in English and Hindi.
 */
class CmsPages
{
    public function published(CmsPageKey $key): ?CmsPageVersion
    {
        return CmsPageVersion::query()->where('page_key', $key->value)->where('status', CmsPageStatus::Published->value)->first();
    }

    public function draft(CmsPageKey $key): ?CmsPageVersion
    {
        return CmsPageVersion::query()->where('page_key', $key->value)->where('status', CmsPageStatus::Draft->value)->first();
    }

    /** @return Collection<string, array{published: CmsPageVersion|null, draft: CmsPageVersion|null, versions: int}> by key */
    public function overview(): Collection
    {
        $current = CmsPageVersion::query()->with(['creator', 'editor', 'publisher'])
            ->whereIn('status', [CmsPageStatus::Published->value, CmsPageStatus::Draft->value])->get();
        $counts = CmsPageVersion::query()->toBase()->select('page_key')->selectRaw('COUNT(*) AS total')->groupBy('page_key')
            ->pluck('total', 'page_key');

        return collect(CmsPageKey::cases())->mapWithKeys(fn (CmsPageKey $key) => [$key->value => [
            'published' => $current->first(fn (CmsPageVersion $v) => $v->page_key === $key && $v->status === CmsPageStatus::Published),
            'draft' => $current->first(fn (CmsPageVersion $v) => $v->page_key === $key && $v->status === CmsPageStatus::Draft),
            'versions' => (int) ($counts[$key->value] ?? 0),
        ]]);
    }

    /**
     * Creates the page's draft or updates the existing one.
     *
     * @param  array{title_en: string, title_hi?: string|null, body_en: string, body_hi?: string|null, change_note?: string|null}  $data
     */
    public function saveDraft(CmsPageKey $key, array $data, User $actor): CmsPageVersion
    {
        return DB::transaction(function () use ($key, $data, $actor) {
            $draft = CmsPageVersion::query()->where('page_key', $key->value)->where('status', CmsPageStatus::Draft->value)
                ->lockForUpdate()->first();
            $content = $this->content($data);
            if ($draft !== null) {
                $draft->fill([...$content, 'updated_by' => $actor->id])->save();

                return $draft;
            }

            return $this->newDraft($key, $content, $actor);
        });
    }

    /** A new draft with the content of an older version. Throws `cms_draft_exists` when the page already has a draft. */
    public function copy(CmsPageVersion $from, User $actor): CmsPageVersion
    {
        return DB::transaction(function () use ($from, $actor) {
            if (CmsPageVersion::query()->where('page_key', $from->page_key->value)->where('status', CmsPageStatus::Draft->value)->lockForUpdate()->exists()) {
                throw new RuntimeException('cms_draft_exists');
            }

            return $this->newDraft($from->page_key, [
                'title_en' => $from->title_en, 'title_hi' => $from->title_hi, 'body_en' => $from->body_en, 'body_hi' => $from->body_hi,
                'change_note' => null,
            ], $actor, $from->version);
        });
    }

    /** Publishes the page's draft. Throws `cms_no_draft` when there is none. Returns [published, previously published]. */
    public function publish(CmsPageKey $key, User $actor, ?string $changeNote): array
    {
        return DB::transaction(function () use ($key, $actor, $changeNote) {
            $draft = CmsPageVersion::query()->where('page_key', $key->value)->where('status', CmsPageStatus::Draft->value)->lockForUpdate()->first();
            if ($draft === null) {
                throw new RuntimeException('cms_no_draft');
            }
            $previous = CmsPageVersion::query()->where('page_key', $key->value)->where('status', CmsPageStatus::Published->value)->lockForUpdate()->first();
            $previous?->forceFill(['status' => CmsPageStatus::Archived, 'archived_at' => now()])->save();
            $draft->forceFill(array_filter([
                'status' => CmsPageStatus::Published,
                'published_at' => now(),
                'published_by' => $actor->id,
                'change_note' => $changeNote !== null && trim($changeNote) !== '' ? trim($changeNote) : null,
            ], fn ($v) => $v !== null))->save();

            return [$draft, $previous];
        });
    }

    /** Archives the page's draft (kept in the history). Throws `cms_no_draft` when there is none. */
    public function discardDraft(CmsPageKey $key): CmsPageVersion
    {
        $draft = $this->draft($key) ?? throw new RuntimeException('cms_no_draft');
        $draft->forceFill(['status' => CmsPageStatus::Archived, 'archived_at' => now()])->save();

        return $draft;
    }

    /** @param  array<string, mixed>  $content */
    private function newDraft(CmsPageKey $key, array $content, User $actor, ?int $basedOn = null): CmsPageVersion
    {
        $latest = (int) CmsPageVersion::query()->where('page_key', $key->value)->max('version');

        return CmsPageVersion::query()->create([
            ...$content,
            'page_key' => $key,
            'version' => $latest + 1,
            'status' => CmsPageStatus::Draft,
            'based_on_version' => $basedOn ?? $this->published($key)?->version,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function content(array $data): array
    {
        $blank = fn ($v) => $v === null || trim((string) $v) === '' ? null : (string) $v;

        return [
            'title_en' => trim((string) $data['title_en']),
            'title_hi' => $blank($data['title_hi'] ?? null) === null ? null : trim((string) $data['title_hi']),
            'body_en' => (string) $data['body_en'],
            'body_hi' => $blank($data['body_hi'] ?? null),
            'change_note' => $blank($data['change_note'] ?? null) === null ? null : trim((string) $data['change_note']),
        ];
    }
}

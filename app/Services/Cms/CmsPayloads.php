<?php

namespace App\Services\Cms;

use App\Models\CmsPageVersion;

/**
 * API shapes of CMS pages (Phase 16, D10). The public shape is one language (Hindi when asked for and written, otherwise
 * English; `content_locale` says which) and never names admins. The admin shapes carry both languages and who changed what.
 */
class CmsPayloads
{
    /** @return array<string, mixed> */
    public function forPublic(CmsPageVersion $v, string $locale): array
    {
        $hindi = $locale === 'hi' && filled($v->title_hi) && filled($v->body_hi);

        return [
            'key' => $v->page_key->value,
            'title' => $hindi ? $v->title_hi : $v->title_en,
            'body' => $hindi ? $v->body_hi : $v->body_en,
            'content_locale' => $hindi ? 'hi' : 'en',
            'requested_locale' => $locale,
            'version' => $v->version,
            'published_at' => $v->published_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> without the bodies (lists, history) */
    public function summary(CmsPageVersion $v): array
    {
        return [
            'uuid' => $v->uuid,
            'key' => $v->page_key->value,
            'version' => $v->version,
            'status' => $v->status->value,
            'title_en' => $v->title_en,
            'title_hi' => $v->title_hi,
            'has_hindi' => filled($v->title_hi) && filled($v->body_hi),
            'change_note' => $v->change_note,
            'based_on_version' => $v->based_on_version,
            'created_by' => $v->creator === null ? null : ['uuid' => $v->creator->uuid, 'name' => $v->creator->name],
            'updated_by' => $v->editor === null ? null : ['uuid' => $v->editor->uuid, 'name' => $v->editor->name],
            'published_by' => $v->publisher === null ? null : ['uuid' => $v->publisher->uuid, 'name' => $v->publisher->name],
            'published_at' => $v->published_at?->toIso8601String(),
            'archived_at' => $v->archived_at?->toIso8601String(),
            'created_at' => $v->created_at?->toIso8601String(),
            'updated_at' => $v->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> with both bodies */
    public function full(CmsPageVersion $v): array
    {
        return [...$this->summary($v), 'body_en' => $v->body_en, 'body_hi' => $v->body_hi];
    }
}

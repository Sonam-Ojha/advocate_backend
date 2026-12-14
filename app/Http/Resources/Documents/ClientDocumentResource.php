<?php

namespace App\Http\Resources\Documents;

use App\Models\Document;
use App\Models\DocumentShare;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shared document as the client sees it: title, category, case and the
 * current file only. Never the description, tags, folder, access level,
 * version history, extracted text, other clients or the activity log.
 *
 * @mixin Document
 */
class ClientDocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Document $d */
        $d = $this->resource;
        $v = $d->currentVersion;
        /** @var DocumentShare|null $share */
        $share = $d->activeShares->first(fn (DocumentShare $s) => $s->client?->user_id === $request->user()?->id);

        return [
            'uuid' => $d->uuid,
            'title' => $d->title,
            'category' => $d->category->value,
            'case' => ['uuid' => $d->legalCase->uuid, 'title' => $d->legalCase->title, 'case_number' => $d->legalCase->case_number],
            'file' => $v ? [
                'extension' => $v->extension,
                'mime_type' => $v->mime_type,
                'size_bytes' => $v->size_bytes,
                'page_count' => $v->page_count,
                'previewable' => $v->isPreviewable(),
                'updated_at' => $v->created_at?->toIso8601String(),
            ] : null,
            'shared_at' => $share?->shared_at?->toIso8601String(),
            'shared_by' => $d->uploader ? ['name' => $d->uploader->name] : null,
        ];
    }
}

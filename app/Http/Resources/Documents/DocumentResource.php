<?php

namespace App\Http\Resources\Documents;

use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\DocumentVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A document for advocates. Expects case, folder, tags, currentVersion(.uploader),
 * uploader and activeShares.client loaded, plus versions_count.
 *
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    public bool $canChangeAccess = false;

    public function withAccess(bool $canChangeAccess): static
    {
        $this->canChangeAccess = $canChangeAccess;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Document $d */
        $d = $this->resource;
        /** @var DocumentVersion|null $v */
        $v = $d->currentVersion;

        return [
            'uuid' => $d->uuid,
            'title' => $d->title,
            'description' => $d->description,
            'category' => $d->category->value,
            'access_level' => $d->access_level->value,
            'archived_at' => $d->archived_at?->toIso8601String(),
            'case' => [
                'uuid' => $d->legalCase->uuid,
                'title' => $d->legalCase->title,
                'case_number' => $d->legalCase->case_number,
                'archived' => $d->legalCase->isArchived(),
            ],
            'folder' => $d->folder ? ['uuid' => $d->folder->uuid, 'name' => $d->folder->name] : null,
            'tags' => $d->tags->pluck('name')->values()->all(),
            'file' => $v ? DocumentVersionResource::make($v)->resolve($request) : null,
            'versions_count' => (int) ($d->versions_count ?? 1),
            'text' => $v ? [
                'status' => $v->ocr_status->value,
                'engine' => $v->ocr_engine,
                'languages' => $v->ocr_languages,
                'confidence' => $v->ocr_confidence,
                'excerpt' => $v->ocr_text ? Str::limit(preg_replace('/\s+/u', ' ', $v->ocr_text) ?? '', 240) : null,
            ] : null,
            'shared_with' => $d->activeShares
                ->map(fn (DocumentShare $s) => ['uuid' => $s->client->uuid, 'name' => $s->client->name, 'shared_at' => $s->shared_at?->toIso8601String()])
                ->values()->all(),
            'uploaded_by' => $d->uploader ? ['name' => $d->uploader->name] : null,
            'can_change_access' => $this->canChangeAccess,
            'created_at' => $d->created_at?->toIso8601String(),
            'updated_at' => $d->updated_at?->toIso8601String(),
        ];
    }
}

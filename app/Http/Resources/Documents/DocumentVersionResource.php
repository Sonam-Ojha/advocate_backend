<?php

namespace App\Http\Resources\Documents;

use App\Models\DocumentVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentVersion
 */
class DocumentVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DocumentVersion $v */
        $v = $this->resource;

        return [
            'uuid' => $v->uuid,
            'version_number' => $v->version_number,
            'source' => $v->source->value,
            'original_name' => $v->original_name,
            'extension' => $v->extension,
            'mime_type' => $v->mime_type,
            'size_bytes' => $v->size_bytes,
            'page_count' => $v->page_count,
            'width' => $v->width,
            'height' => $v->height,
            'previewable' => $v->isPreviewable(),
            'ocr_status' => $v->ocr_status->value,
            'uploaded_by' => $v->uploader ? ['name' => $v->uploader->name] : null,
            'created_at' => $v->created_at?->toIso8601String(),
        ];
    }
}

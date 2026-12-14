<?php

namespace App\Http\Resources\Documents;

use App\Models\DocumentFolder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DocumentFolder
 */
class DocumentFolderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DocumentFolder $f */
        $f = $this->resource;

        return [
            'uuid' => $f->uuid,
            'name' => $f->name,
            'documents_count' => (int) ($f->documents_count ?? 0),
            'created_at' => $f->created_at?->toIso8601String(),
        ];
    }
}

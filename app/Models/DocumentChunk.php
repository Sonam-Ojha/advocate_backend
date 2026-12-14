<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A passage of a document's extracted text with its embedding (Phase 10),
 * used to find what the assistant should read. Rebuilt for a new version.
 */
#[Fillable(['document_id', 'document_version_id', 'position', 'content', 'embedding', 'embedding_model', 'created_at'])]
class DocumentChunk extends Model
{
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return list<float>|null */
    public function vector(): ?array
    {
        if ($this->embedding === null || $this->embedding === '') {
            return null;
        }
        $vector = json_decode((string) $this->embedding, true);

        return is_array($vector) && $vector !== [] ? array_map('floatval', $vector) : null;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A passage of a library entry's imported text with its local embedding, used
 * to find what the assistant should read for a legal question. Rebuilt when
 * the entry's text changes.
 */
#[Fillable(['legal_source_id', 'legal_source_section_id', 'position', 'content', 'embedding', 'embedding_model', 'created_at'])]
class LegalSourceChunk extends Model
{
    public const UPDATED_AT = null;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    /** @return BelongsTo<LegalSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LegalSource::class, 'legal_source_id');
    }

    /** @return BelongsTo<LegalSourceSection, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(LegalSourceSection::class, 'legal_source_section_id');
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

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A practice-wide document tag (unique name per organization). */
#[Fillable(['organization_id', 'name'])]
#[Hidden(['id', 'organization_id', 'pivot', 'created_at', 'updated_at'])]
class DocumentTag extends Model
{
    /** @return BelongsToMany<Document, $this> */
    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'document_tag');
    }
}

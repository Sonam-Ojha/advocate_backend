<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An amendment of an act in the legal reference library: the amending act, its dates and the sections it changed. */
#[Fillable(['legal_source_id', 'title', 'act_number', 'year', 'enacted_on', 'effective_on', 'sections', 'note', 'source_url', 'position'])]
class LegalSourceAmendment extends Model
{
    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sections' => 'array', 'enacted_on' => 'date', 'effective_on' => 'date', 'year' => 'integer', 'position' => 'integer'];
    }

    /** @return BelongsTo<LegalSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LegalSource::class, 'legal_source_id');
    }
}

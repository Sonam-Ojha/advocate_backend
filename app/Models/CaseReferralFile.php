<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file of a referral: a copy in the referral's own storage (Phase 13).
 */
#[Fillable(['title'])]
#[Hidden(['id', 'referral_id', 'source_document_id', 'disk', 'path', 'checksum', 'added_by'])]
class CaseReferralFile extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'removed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<CaseReferral, $this> */
    public function referral(): BelongsTo
    {
        return $this->belongsTo(CaseReferral::class, 'referral_id');
    }
}

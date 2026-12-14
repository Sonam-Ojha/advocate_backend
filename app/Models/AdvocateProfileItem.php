<?php

namespace App\Models;

use App\Enums\ProfileItemKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A practice area, court, qualification or language of a network profile (Phase 13).
 */
#[Fillable(['kind', 'value', 'lookup_key', 'position'])]
#[Hidden(['id', 'profile_id'])]
class AdvocateProfileItem extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'kind' => ProfileItemKind::class,
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<AdvocateNetworkProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(AdvocateNetworkProfile::class, 'profile_id');
    }
}

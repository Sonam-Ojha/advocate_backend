<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Super Admin's global setting of one feature (Phase 16, D5): on, off or the .env default (null), and whether
 * advocates need verification. Written only through App\Services\Features\FeatureControl.
 */
class FeatureSetting extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['id', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'requires_verification' => 'boolean', 'beta' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

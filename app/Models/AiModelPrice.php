<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Admin-entered token price of an AI provider / model for the cost estimate (Phase 17, D16). Minor units per million tokens;
 * `model` null = the provider's default. Dates are platform-timezone calendar days (`Y-m-d` strings); a new price closes the
 * previous open one, so the history stays.
 */
class AiModelPrice extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'created_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['input_minor_per_million' => 'integer', 'output_minor_per_million' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

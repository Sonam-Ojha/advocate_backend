<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A request slot held by an AI turn between the limit check and its recorded provider call (Phase 16). Created and
 * removed only by App\Services\Ai\AiUsage (reserve / release); an abandoned slot stops counting at `expires_at`.
 */
class AiUsageReservation extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }
}

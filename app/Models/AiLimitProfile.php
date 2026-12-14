<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * AI limits for a group of users (Phase 16): `complimentary` = advocates with valid complimentary access. When enabled,
 * its values replace the platform defaults for them (null = no limit); a per-user override still wins.
 */
class AiLimitProfile extends Model
{
    public const COMPLIMENTARY = 'complimentary';

    public const LIMITS = ['daily_request_limit', 'monthly_request_limit', 'daily_token_limit', 'monthly_token_limit'];

    protected $guarded = ['id'];

    protected $hidden = ['id', 'updated_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'daily_request_limit' => 'integer',
            'monthly_request_limit' => 'integer',
            'daily_token_limit' => 'integer',
            'monthly_token_limit' => 'integer',
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Platform AI settings (one row, Phase 09): default provider, ordered fallback
 * providers and default per-user limits. Missing values fall back to
 * config('legalworkspace.ai').
 */
#[Fillable([
    'default_provider', 'fallback_providers', 'fallback_enabled', 'daily_request_limit', 'monthly_request_limit',
    'daily_token_limit', 'monthly_token_limit', 'max_output_tokens', 'updated_by',
])]
class AiSetting extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fallback_providers' => 'array',
            'fallback_enabled' => 'boolean',
            'daily_request_limit' => 'integer',
            'monthly_request_limit' => 'integer',
            'daily_token_limit' => 'integer',
            'monthly_token_limit' => 'integer',
            'max_output_tokens' => 'integer',
        ];
    }
}

<?php

namespace App\Models;

use App\Enums\AiProviderKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Super Admin settings of one AI provider (Phase 09). `api_key` is encrypted
 * with the application key and never leaves the backend.
 */
#[Fillable([
    'key', 'enabled', 'model', 'base_url', 'api_key', 'timeout_seconds', 'input_price_per_million',
    'output_price_per_million', 'last_tested_at', 'last_test_status', 'last_test_error', 'updated_by',
])]
#[Hidden(['id', 'api_key', 'updated_by'])]
class AiProvider extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'key' => AiProviderKey::class,
            'enabled' => 'boolean',
            'api_key' => 'encrypted',
            'timeout_seconds' => 'integer',
            'input_price_per_million' => 'decimal:4',
            'output_price_per_million' => 'decimal:4',
            'last_tested_at' => 'datetime',
        ];
    }
}

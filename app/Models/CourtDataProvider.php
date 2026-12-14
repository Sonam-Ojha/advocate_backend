<?php

namespace App\Models;

use App\Enums\CourtProviderKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Super Admin settings of one court data provider (Phase 12). `api_key` is
 * encrypted with the application key and never leaves the backend.
 */
#[Fillable(['key', 'enabled', 'base_url', 'api_key', 'timeout_seconds', 'last_tested_at', 'last_test_status', 'last_test_error', 'updated_by'])]
#[Hidden(['id', 'api_key', 'updated_by'])]
class CourtDataProvider extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'key' => CourtProviderKey::class,
            'enabled' => 'boolean',
            'api_key' => 'encrypted',
            'timeout_seconds' => 'integer',
            'last_tested_at' => 'datetime',
        ];
    }
}

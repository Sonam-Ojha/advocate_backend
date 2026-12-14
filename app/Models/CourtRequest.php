<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One call to a court data provider (Phase 12): provider, purpose, result,
 * failure code and duration. Never the CNR, the case or what came back.
 */
class CourtRequest extends Model
{
    public const PURPOSE_CASE_STATUS = 'case_status';

    public const PURPOSE_CONNECTION_TEST = 'connection_test';

    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['latency_ms' => 'integer', 'created_at' => 'datetime'];
    }
}

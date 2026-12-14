<?php

namespace App\Models;

use App\Enums\CourtReportingMode;
use Illuminate\Database\Eloquent\Model;

/**
 * Court tracker settings (one row, Phase 12). Missing values fall back to
 * config('legalworkspace.courts'); read them through App\Services\Courts\CourtSettings.
 */
class CourtSetting extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'reporting_mode' => CourtReportingMode::class,
            'approaching_items' => 'integer',
            'stale_minutes' => 'integer',
        ];
    }
}

<?php

namespace App\Models;

use App\Enums\ReportChannel;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A scheduled business report (Phase 17, D18; docs/SCHEDULED_REPORTS.md). Changed only through
 * App\Services\Reports\ReportSchedules; archived instead of deleted so its run history stays.
 */
#[Hidden(['id', 'created_by', 'updated_by'])]
class ReportSchedule extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'type' => ReportType::class,
            'frequency' => ReportFrequency::class,
            'format' => ReportFormat::class,
            'channel' => ReportChannel::class,
            'days_of_week' => 'array',
            'days_of_month' => 'array',
            'recipients' => 'array',
            'metrics' => 'array',
            'filters' => 'array',
            'active' => 'boolean',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    /** @return HasMany<ReportRun, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(ReportRun::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

<?php

namespace App\Models;

use App\Enums\ReportFormat;
use App\Enums\ReportRunStatus;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One generated period of a scheduled report (Phase 17, D18). Unique per schedule + period. `period_start` / `period_end` are
 * plain `Y-m-d` strings (no cast, so the unique key compares the same text on SQLite and MySQL). The file is on the private
 * reports disk and is only streamed by the console after a permission check; `file_path` is never returned.
 */
#[Hidden(['id', 'report_schedule_id', 'requested_by', 'file_path'])]
class ReportRun extends Model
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
            'status' => ReportRunStatus::class,
            'format' => ReportFormat::class,
            'file_size' => 'integer',
            'row_count' => 'integer',
            'recipients_notified' => 'integer',
            'recipients_skipped' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<ReportSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ReportSchedule::class, 'report_schedule_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function periodStart(): string
    {
        return substr((string) $this->period_start, 0, 10);
    }

    public function periodEnd(): string
    {
        return substr((string) $this->period_end, 0, 10);
    }
}

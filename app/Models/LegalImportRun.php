<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One import into the legal reference library: what was asked for, how many
 * entries were really created / updated / left unchanged / refused, and why
 * the refused ones failed (`errors`: item + code, never text).
 */
#[Fillable(['type', 'params', 'status', 'requested', 'created_count', 'updated_count', 'unchanged_count', 'failed_count', 'errors', 'started_by', 'started_at', 'finished_at'])]
#[Hidden(['id', 'started_by'])]
class LegalImportRun extends Model
{
    use HasUuids;

    public const TYPE_FILE = 'file';

    public const TYPE_CATALOGUE = 'catalogue';

    public const TYPE_SUPREME_COURT = 'sc_open_data';

    public const TYPE_HIGH_COURT = 'hc_open_data';

    public const TYPE_UPDATE_CHECK = 'update_check';

    public const TYPE_REINDEX = 'reindex';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_PARTIAL = 'partial';

    public const STATUS_FAILED = 'failed';

    public const MAX_ERRORS = 50;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'params' => 'array',
            'errors' => 'array',
            'requested' => 'integer',
            'created_count' => 'integer',
            'updated_count' => 'integer',
            'unchanged_count' => 'integer',
            'failed_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_PARTIAL, self::STATUS_FAILED], true);
    }

    /** @return BelongsTo<User, $this> */
    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}

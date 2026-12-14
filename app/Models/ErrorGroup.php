<?php

namespace App\Models;

use App\Enums\ErrorGroupStatus;
use App\Enums\ErrorSource;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Errors with the same fingerprint (Phase 19, D9). Written only by App\Services\System\ErrorMonitor; cleaned text only. */
class ErrorGroup extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'fingerprint', 'status_changed_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'source' => ErrorSource::class,
            'status' => ErrorGroupStatus::class,
            'count' => 'integer',
            'line' => 'integer',
            'status_code' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'status_changed_at' => 'datetime',
            'regressed_at' => 'datetime',
            'last_notified_at' => 'datetime',
        ];
    }

    /** @return HasMany<ErrorOccurrence, $this> */
    public function occurrences(): HasMany
    {
        return $this->hasMany(ErrorOccurrence::class);
    }

    /** @return BelongsTo<User, $this> */
    public function statusChangedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'status_changed_by');
    }
}

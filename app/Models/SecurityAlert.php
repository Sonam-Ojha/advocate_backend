<?php

namespace App\Models;

use App\Enums\SecurityAlertRule;
use App\Enums\SecurityAlertSeverity;
use App\Enums\SecurityAlertStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A suspicious sign-in alert (Phase 19, D4). Raised only through App\Services\Security\SecurityAlerts and handled only
 * through App\Services\Security\SecurityAlertConsole. `details` holds counts only (never an identifier, a code or a full IP).
 */
class SecurityAlert extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'acknowledged_by', 'resolved_by', 'dedupe_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rule' => SecurityAlertRule::class,
            'severity' => SecurityAlertSeverity::class,
            'status' => SecurityAlertStatus::class,
            'details' => 'array',
            'occurrences' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function acknowledgedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acknowledged_by');
    }

    /** @return BelongsTo<User, $this> */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}

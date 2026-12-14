<?php

namespace App\Models;

use App\Enums\VerificationRequestStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A manual advocate verification request (Phase 16, D6). Changed only through App\Services\People\AdvocateVerification;
 * the verified badge still comes only from `advocate_profiles.verification_status`.
 */
class AdvocateVerificationRequest extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected $hidden = ['id', 'user_id', 'decided_by', 'reverification_by'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => VerificationRequestStatus::class,
            'enrollment_date' => 'date',
            'info_requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reverification_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** @return HasMany<AdvocateVerificationDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(AdvocateVerificationDocument::class, 'request_id')->orderBy('id');
    }

    public function isOpen(): bool
    {
        return $this->status->isOpen();
    }
}

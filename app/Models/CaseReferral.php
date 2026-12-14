<?php

namespace App\Models;

use App\Enums\CaseCategory;
use App\Enums\ReferralStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A case referred by one advocate to another (Phase 13). It holds only what
 * the sender wrote; `case_id` is the sender's own link and is never shown to
 * the recipient.
 */
#[Fillable(['title', 'case_reference', 'court', 'case_type', 'description', 'consent_note'])]
#[Hidden(['id', 'from_user_id', 'to_user_id', 'organization_id', 'case_id', 'dedupe_key'])]
class CaseReferral extends Model
{
    use HasUuids;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => ReferralStatus::class,
            'case_type' => CaseCategory::class,
            'consent_confirmed' => 'boolean',
            'consent_confirmed_at' => 'datetime',
            'responded_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'from_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return HasMany<CaseReferralFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(CaseReferralFile::class, 'referral_id');
    }

    /** @return HasMany<CaseReferralEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(CaseReferralEvent::class, 'referral_id');
    }
}

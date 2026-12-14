<?php

namespace App\Models;

use App\Enums\HearingStatus;
use Database\Factories\HearingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One hearing of a case (Phase 07). Practice data: organization_id is the
 * tenant; access always goes through the case (App\Services\Hearings\HearingAccess).
 * hearing_time is local time in the practice timezone.
 */
#[Fillable([
    'hearing_date', 'hearing_time', 'court_name', 'courtroom', 'judge_name', 'purpose', 'notes',
])]
#[Hidden(['id', 'organization_id', 'case_id', 'previous_hearing_id', 'assigned_to', 'created_by', 'updated_by'])]
class Hearing extends Model
{
    /** @use HasFactory<HearingFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'hearing_date' => 'date',
            'status' => HearingStatus::class,
            'outcome_recorded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Hearing, $this> */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(Hearing::class, 'previous_hearing_id');
    }

    /** The hearing this one was adjourned / continued to. @return HasOne<Hearing, $this> */
    public function next(): HasOne
    {
        return $this->hasOne(Hearing::class, 'previous_hearing_id');
    }

    /** @return HasMany<HearingReminder, $this> */
    public function reminders(): HasMany
    {
        return $this->hasMany(HearingReminder::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Member the hearing is assigned to (Phase 08); null = the case's responsible advocate.
     *
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function isScheduled(): bool
    {
        return $this->status === HearingStatus::Scheduled;
    }

    /** "HH:MM" or null. */
    public function time(): ?string
    {
        return $this->hearing_time ? substr((string) $this->hearing_time, 0, 5) : null;
    }
}

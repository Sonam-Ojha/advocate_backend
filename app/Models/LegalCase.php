<?php

namespace App\Models;

use App\Enums\CaseCategory;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\ClientSide;
use Database\Factories\LegalCaseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A legal matter (table `cases`; "Case" is a reserved word in PHP).
 * Practice data, tenant column organization_id, responsible advocate
 * advocate_id. Access rules: App\Services\Practice\PracticeAccess and
 * App\Services\Practice\ClientPortalAccess.
 */
#[Fillable([
    'title', 'case_number', 'cnr_number', 'filing_year', 'category', 'case_type',
    'court_name', 'court_location', 'judge_name', 'petitioner', 'respondent',
    'opposing_advocate', 'client_side', 'status', 'priority', 'filed_on',
    'next_hearing_date', 'description',
])]
#[Hidden(['id', 'organization_id', 'advocate_id'])]
class LegalCase extends Model
{
    /** @use HasFactory<LegalCaseFactory> */
    use HasFactory, HasUuids;

    protected $table = 'cases';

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
            'category' => CaseCategory::class,
            'status' => CaseStatus::class,
            'priority' => CasePriority::class,
            'client_side' => ClientSide::class,
            'filing_year' => 'integer',
            'filed_on' => 'date',
            'next_hearing_date' => 'date',
            'archived_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function advocate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advocate_id');
    }

    /**
     * Case team (Phase 08): members working on the case besides the
     * responsible advocate.
     *
     * @return BelongsToMany<User, $this>
     */
    public function team(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'case_members', 'case_id', 'user_id')->withPivot('added_by')->withTimestamps();
    }

    /** @return BelongsToMany<Client, $this> */
    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'case_client', 'case_id', 'client_id')->withTimestamps();
    }

    /** @return HasMany<CaseAct, $this> */
    public function acts(): HasMany
    {
        return $this->hasMany(CaseAct::class, 'case_id')->orderBy('position');
    }

    /** @return HasMany<CaseNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(CaseNote::class, 'case_id');
    }

    /** @return HasMany<CaseActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(CaseActivity::class, 'case_id');
    }

    /** @return HasMany<Document, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'case_id');
    }

    /** @return HasMany<DocumentFolder, $this> */
    public function documentFolders(): HasMany
    {
        return $this->hasMany(DocumentFolder::class, 'case_id')->orderBy('name');
    }

    /** Phase 07. @return HasMany<Hearing, $this> */
    public function hearings(): HasMany
    {
        return $this->hasMany(Hearing::class, 'case_id');
    }

    /** Phase 12: what the court says about the case. @return HasOne<CourtCaseTracking, $this> */
    public function courtTracking(): HasOne
    {
        return $this->hasOne(CourtCaseTracking::class, 'case_id');
    }

    /** Phase 12: hearing history and orders from the court record. @return HasMany<CourtCaseEntry, $this> */
    public function courtEntries(): HasMany
    {
        return $this->hasMany(CourtCaseEntry::class, 'case_id');
    }

    /** Phase 12. @return HasMany<CauseListItem, $this> */
    public function causeListItems(): HasMany
    {
        return $this->hasMany(CauseListItem::class, 'case_id');
    }

    /** Phase 07. @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'case_id');
    }

    /** @param  Builder<LegalCase>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('cases.archived_at');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }
}

<?php

namespace App\Models;

use App\Enums\CourtDataSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the court says about one case (Phase 12): status, stage, numbers and
 * dates, with the source of the information. Practice data: reached only
 * through the case (App\Services\Courts\CourtTracking).
 */
#[Fillable([
    'court_status', 'stage', 'filing_number', 'registration_number', 'court_and_judge',
    'first_hearing_date', 'next_hearing_date', 'decision_date', 'disposal_nature',
])]
#[Hidden(['id', 'organization_id', 'case_id', 'updated_by'])]
class CourtCaseTracking extends Model
{
    use HasUuids;

    /** The fields a person or a provider fills in. */
    public const FIELDS = [
        'court_status', 'stage', 'filing_number', 'registration_number', 'court_and_judge',
        'first_hearing_date', 'next_hearing_date', 'decision_date', 'disposal_nature',
    ];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'first_hearing_date' => 'date',
            'next_hearing_date' => 'date',
            'decision_date' => 'date',
            'source' => CourtDataSource::class,
            'synced_at' => 'datetime',
            'sync_attempted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

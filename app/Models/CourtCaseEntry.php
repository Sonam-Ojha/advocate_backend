<?php

namespace App\Models;

use App\Enums\CourtDataSource;
use App\Enums\CourtEntryKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a case's court record (Phase 12): a hearing that took place or
 * an order, from a court data provider or typed by the advocate. Entries of
 * a provider are never edited by hand.
 */
#[Fillable(['entry_date', 'title', 'details', 'next_date', 'judge', 'order_url'])]
#[Hidden(['id', 'organization_id', 'case_id', 'document_id', 'created_by', 'external_ref'])]
class CourtCaseEntry extends Model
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
            'kind' => CourtEntryKind::class,
            'entry_date' => 'date',
            'next_date' => 'date',
            'source' => CourtDataSource::class,
        ];
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isManual(): bool
    {
        return $this->source === CourtDataSource::Manual;
    }
}

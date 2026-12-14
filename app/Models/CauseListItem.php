<?php

namespace App\Models;

use App\Enums\CourtDataSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a case stands on one day's cause list of a court room (Phase 12).
 * Practice data (it names the advocate's case): reached only through the
 * case. The live board uses the item number to tell the advocate when the
 * matter is coming up.
 */
#[Fillable(['list_date', 'item_number', 'notes'])]
#[Hidden(['id', 'organization_id', 'case_id', 'hearing_id', 'courtroom_id', 'created_by'])]
class CauseListItem extends Model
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
        return ['list_date' => 'date', 'item_number' => 'integer', 'source' => CourtDataSource::class];
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<Courtroom, $this> */
    public function courtroom(): BelongsTo
    {
        return $this->belongsTo(Courtroom::class);
    }

    /** @return BelongsTo<Hearing, $this> */
    public function hearing(): BelongsTo
    {
        return $this->belongsTo(Hearing::class);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

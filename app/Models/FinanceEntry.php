<?php

namespace App\Models;

use App\Enums\FinanceCategory;
use App\Enums\FinanceDirection;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * An expense or an "other income" entry of a practice (Phase 13). Client fee
 * income is not copied here. Deleted entries are kept (soft delete) for the audit.
 */
#[Fillable(['entry_date', 'description', 'party', 'method', 'reference'])]
#[Hidden(['id', 'organization_id', 'custom_category_id', 'case_id', 'client_id', 'created_by', 'updated_by'])]
class FinanceEntry extends Model
{
    use HasUuids, SoftDeletes;

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'direction' => FinanceDirection::class,
            'category' => FinanceCategory::class,
            'entry_date' => 'date',
            'amount_minor' => 'integer',
            'method' => PaymentMethod::class,
        ];
    }

    /** @return BelongsTo<FinanceCustomCategory, $this> */
    public function customCategory(): BelongsTo
    {
        return $this->belongsTo(FinanceCustomCategory::class, 'custom_category_id');
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<FinanceEntryFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(FinanceEntryFile::class, 'entry_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}

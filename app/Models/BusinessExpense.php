<?php

namespace App\Models;

use App\Enums\ExpenseCategory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A platform business expense (Phase 17, D17), separate from advocates' own finances. Never edited in amount and never
 * deleted: a correction voids the row (reason) and adds a replacement that points back through `replaces_id`
 * (App\Services\Analytics\BusinessExpenses). `spent_on` is a `Y-m-d` string.
 */
class BusinessExpense extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    protected $hidden = ['id', 'created_by', 'voided_by', 'replaces_id'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['category' => ExpenseCategory::class, 'amount_minor' => 'integer', 'voided_at' => 'datetime'];
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return BelongsTo<self, $this> */
    public function replaces(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaces_id');
    }
}

<?php

namespace App\Models;

use App\Enums\FinanceDirection;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * A practice's own income or expense category (Phase 13).
 */
#[Fillable(['name'])]
#[Hidden(['id', 'organization_id', 'created_by', 'lookup_key'])]
class FinanceCustomCategory extends Model
{
    use HasUuids;

    protected $table = 'finance_categories';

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
            'is_active' => 'boolean',
        ];
    }
}

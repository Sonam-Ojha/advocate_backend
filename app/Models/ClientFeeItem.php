<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * A line of a client fee (Phase 13).
 */
#[Fillable(['description', 'quantity_hundredths', 'rate_minor', 'amount_minor', 'position'])]
#[Hidden(['id', 'fee_id'])]
class ClientFeeItem extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity_hundredths' => 'integer',
            'rate_minor' => 'integer',
            'amount_minor' => 'integer',
            'position' => 'integer',
        ];
    }
}

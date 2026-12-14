<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Part of a client payment applied to a fee (Phase 13).
 */
#[Fillable(['amount_minor'])]
#[Hidden(['id', 'payment_id', 'fee_id'])]
class ClientPaymentAllocation extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
        ];
    }

    /** @return BelongsTo<ClientPayment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(ClientPayment::class, 'payment_id');
    }

    /** @return BelongsTo<ClientFee, $this> */
    public function fee(): BelongsTo
    {
        return $this->belongsTo(ClientFee::class, 'fee_id');
    }
}

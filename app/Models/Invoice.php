<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Invoice for one successful payment (Phase 11), written once by
 * App\Services\Billing\PaymentWebhooks and never changed afterwards.
 */
#[Hidden(['id', 'user_id', 'payment_id'])]
class Invoice extends Model
{
    use HasUuids;

    protected $guarded = ['id', 'uuid'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'base_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_minor' => 'integer',
            'amount_minor' => 'integer',
            'period_start' => 'datetime',
            'period_end' => 'datetime',
            'issued_at' => 'datetime',
            // Phase 17 group B.
            'seller_snapshot' => 'array',
            'tax_percent' => 'decimal:2',
            'is_tax_invoice' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}

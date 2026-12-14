<?php

namespace App\Models;

use App\Enums\FeePaymentStatus;
use App\Enums\FeeStatus;
use App\Enums\FeeType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A fee record of a client: the invoice (Phase 13). Practice data. Amounts are
 * integer minor units; `paid_minor` is kept by ClientPayments.
 */
#[Fillable(['title', 'fee_type', 'due_date', 'issue_date', 'notes', 'private_notes'])]
#[Hidden(['id', 'organization_id', 'client_id', 'case_id', 'advocate_id', 'created_by'])]
class ClientFee extends Model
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
            'fee_type' => FeeType::class,
            'status' => FeeStatus::class,
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'tax_basis_points' => 'integer',
            'tax_minor' => 'integer',
            'total_minor' => 'integer',
            'paid_minor' => 'integer',
            'issue_date' => 'date',
            'due_date' => 'date',
            'issued_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'last_reminded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<LegalCase, $this> */
    public function legalCase(): BelongsTo
    {
        return $this->belongsTo(LegalCase::class, 'case_id');
    }

    /** @return BelongsTo<User, $this> */
    public function advocate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'advocate_id');
    }

    /** @return HasMany<ClientFeeItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ClientFeeItem::class, 'fee_id');
    }

    /** @return HasMany<ClientPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(ClientPaymentAllocation::class, 'fee_id');
    }

    public function balanceMinor(): int
    {
        return max(0, $this->total_minor - $this->paid_minor);
    }

    /** Null for a draft or a cancelled fee: nothing is owed on those. */
    public function paymentStatus(string $today): ?FeePaymentStatus
    {
        if ($this->status !== FeeStatus::Issued) {
            return null;
        }
        if ($this->paid_minor >= $this->total_minor) {
            return FeePaymentStatus::Paid;
        }
        if ($this->due_date !== null && $this->due_date->toDateString() < $today) {
            return FeePaymentStatus::Overdue;
        }

        return $this->paid_minor > 0 ? FeePaymentStatus::PartiallyPaid : FeePaymentStatus::Unpaid;
    }
}

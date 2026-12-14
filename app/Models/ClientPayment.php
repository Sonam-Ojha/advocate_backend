<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money received from a client (Phase 13). What is not allocated to a fee is
 * the client's advance. Never deleted: a wrong payment is voided with a reason.
 */
#[Fillable(['method', 'reference', 'paid_on', 'notes'])]
#[Hidden(['id', 'organization_id', 'client_id', 'case_id', 'recorded_by', 'voided_by', 'request_id'])]
class ClientPayment extends Model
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
            'amount_minor' => 'integer',
            'allocated_minor' => 'integer',
            'method' => PaymentMethod::class,
            'paid_on' => 'date',
            'is_advance' => 'boolean',
            'voided_at' => 'datetime',
        ];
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
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /** @return HasMany<ClientPaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(ClientPaymentAllocation::class, 'payment_id');
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function unallocatedMinor(): int
    {
        return $this->isVoided() ? 0 : max(0, $this->amount_minor - $this->allocated_minor);
    }
}

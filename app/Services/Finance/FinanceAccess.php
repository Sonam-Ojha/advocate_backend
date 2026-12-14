<?php

namespace App\Services\Finance;

use App\Enums\ChamberPermission;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\FinanceEntry;
use App\Models\User;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may see and change a practice's money (Phase 13). Every finance query
 * goes through here: the practice named by X-Practice (PracticeAccess), plus
 * `finances.view` to read and `finances.manage` to change. Owners and admins
 * have both; no other role has them unless the owner gives them. In an
 * advocate's own practice that means: the advocate alone. A record of another
 * practice does not exist for the reader (404).
 */
class FinanceAccess
{
    public function __construct(private readonly PracticeAccess $practice) {}

    public function viewer(User $user): PracticeContext
    {
        return $this->practice->contextWith($user, ChamberPermission::ViewFinances);
    }

    public function manager(User $user): PracticeContext
    {
        $context = $this->practice->contextWith($user, ChamberPermission::ViewFinances);
        $this->practice->authorize($context, ChamberPermission::ManageFinances);

        return $context;
    }

    public function today(PracticeContext $context): string
    {
        return $this->practice->today($context);
    }

    /** @return Builder<ClientFee> */
    public function fees(PracticeContext $context): Builder
    {
        return ClientFee::query()->where('client_fees.organization_id', $context->organization->id);
    }

    /** @return Builder<ClientPayment> */
    public function payments(PracticeContext $context): Builder
    {
        return ClientPayment::query()->where('client_payments.organization_id', $context->organization->id);
    }

    /** @return Builder<FinanceEntry> */
    public function entries(PracticeContext $context): Builder
    {
        return FinanceEntry::query()->where('finance_entries.organization_id', $context->organization->id);
    }

    public function findFee(PracticeContext $context, string $uuid): ClientFee
    {
        return $this->fees($context)->where('client_fees.uuid', $uuid)->firstOrFail();
    }

    public function findPayment(PracticeContext $context, string $uuid): ClientPayment
    {
        return $this->payments($context)->where('client_payments.uuid', $uuid)->firstOrFail();
    }

    public function findEntry(PracticeContext $context, string $uuid): FinanceEntry
    {
        return $this->entries($context)->where('finance_entries.uuid', $uuid)->firstOrFail();
    }
}

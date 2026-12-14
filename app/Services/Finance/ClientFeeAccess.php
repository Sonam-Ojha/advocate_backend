<?php

namespace App\Services\Finance;

use App\Enums\FeeStatus;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a client sees of their fees (Phase 13): the issued invoices and the
 * receipts of the client records linked to their account (clients.user_id,
 * not archived). Never a draft, a cancelled invoice, a voided receipt, the
 * advocate's private notes, or anything of another client. Out of scope = 404.
 */
class ClientFeeAccess
{
    /** @return Builder<ClientFee> */
    public function fees(User $user): Builder
    {
        return ClientFee::query()->where('client_fees.status', FeeStatus::Issued->value)
            ->whereHas('client', fn (Builder $q) => $q->where('clients.user_id', $user->id)->whereNull('clients.archived_at'));
    }

    /** @return Builder<ClientPayment> */
    public function payments(User $user): Builder
    {
        return ClientPayment::query()->whereNull('client_payments.voided_at')
            ->whereHas('client', fn (Builder $q) => $q->where('clients.user_id', $user->id)->whereNull('clients.archived_at'));
    }

    public function findFee(User $user, string $uuid): ClientFee
    {
        return $this->fees($user)->where('client_fees.uuid', $uuid)->firstOrFail();
    }

    public function findPayment(User $user, string $uuid): ClientPayment
    {
        return $this->payments($user)->where('client_payments.uuid', $uuid)->firstOrFail();
    }

    /** Today in the practice's timezone (due dates are practice calendar dates). */
    public function today(ClientFee $fee): string
    {
        return now($fee->organization?->timezone ?: (string) config('legalworkspace.practice.default_timezone'))->toDateString();
    }

    /**
     * Totals across the client's invoices.
     *
     * @return array{currency: string, billed_minor: int, paid_minor: int, balance_minor: int, overdue_minor: int, owing_count: int, next_due_date: ?string}
     */
    public function summary(User $user): array
    {
        $summary = ['billed_minor' => 0, 'paid_minor' => 0, 'balance_minor' => 0, 'overdue_minor' => 0, 'owing_count' => 0, 'next_due_date' => null];
        foreach ($this->fees($user)->with('organization')->get() as $fee) {
            $balance = $fee->balanceMinor();
            $summary['billed_minor'] += $fee->total_minor;
            $summary['paid_minor'] += $fee->paid_minor;
            $summary['balance_minor'] += $balance;
            if ($balance === 0) {
                continue;
            }
            $summary['owing_count']++;
            $due = $fee->due_date?->toDateString();
            if ($due !== null && $due < $this->today($fee)) {
                $summary['overdue_minor'] += $balance;
            } elseif ($due !== null) {
                $summary['next_due_date'] = $summary['next_due_date'] === null ? $due : min($summary['next_due_date'], $due);
            }
        }

        return ['currency' => strtoupper((string) config('legalworkspace.finance.currency', 'INR')), ...$summary];
    }
}

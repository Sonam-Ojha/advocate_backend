<?php

namespace App\Services\Finance;

use App\Enums\CaseActivityType;
use App\Enums\FeeStatus;
use App\Enums\FinanceAuditType;
use App\Models\Client;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Money received from clients (Phase 13). A record only: nothing here talks to
 * a payment gateway and no money moves through the platform.
 *
 *  - A payment against a fee is allocated to it up to the fee's balance; what
 *    is left over, and every payment recorded without a fee, is the client's
 *    advance, which can be applied to a fee later.
 *  - Duplicates: every request carries a `request_id` (unique per practice),
 *    so a repeated submit returns the first payment instead of a second one;
 *    and the same client, amount, date, method and reference within two
 *    minutes is refused unless the advocate confirms it is a separate payment.
 *  - A payment is never deleted: a wrong one is voided with a reason, its
 *    allocations are removed and the fees it paid are recalculated.
 *  - Fee rows are locked while they change, so two payments at once cannot
 *    both be allocated to the same balance.
 */
class ClientPayments
{
    public function __construct(
        private readonly FinanceAccess $access,
        private readonly PracticeAccess $practice,
        private readonly ClientFees $fees,
        private readonly FinanceSettings $settings,
        private readonly FinanceAuditLog $audit,
        private readonly CaseActivityLogger $timeline,
        private readonly FeeNotices $notices,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated
     * @return array{0: ClientPayment, 1: bool} the payment and whether this call recorded it
     */
    public function record(PracticeContext $context, array $data): array
    {
        $existing = $this->access->payments($context)->where('request_id', $data['request_id'])->first();
        if ($existing !== null) {
            return [$existing, false];
        }

        $fee = ! empty($data['fee']) ? $this->access->findFee($context, (string) $data['fee']) : null;
        $client = $fee !== null ? $fee->client : $this->practice->findClient($context, (string) ($data['client'] ?? ''));
        if ($fee !== null && ! empty($data['client']) && $client->uuid !== $data['client']) {
            throw ValidationException::withMessages(['client' => __('finance.errors.fee_not_of_client')]);
        }
        $case = $fee?->legalCase;
        if ($fee === null && ! empty($data['case'])) {
            $case = $this->practice->findCase($context, (string) $data['case']);
            if (! $case->clients()->whereKey($client->id)->exists()) {
                throw ValidationException::withMessages(['case' => __('finance.errors.case_not_of_client')]);
            }
        }
        $amount = (int) $data['amount_minor'];

        if (! ($data['confirm_duplicate'] ?? false) && $this->looksRepeated($context, $client, $data, $amount)) {
            ApiAbort::with(__('finance.errors.payment_duplicate'), 'payment_duplicate', 409);
        }

        try {
            $payment = DB::transaction(function () use ($context, $client, $fee, $case, $data, $amount) {
                $payment = new ClientPayment;
                $payment->forceFill([
                    'organization_id' => $context->organization->id,
                    'client_id' => $client->id,
                    'case_id' => $case?->id,
                    'receipt_number' => $this->settings->takeReceiptNumber($context->organization),
                    'amount_minor' => $amount,
                    'allocated_minor' => 0,
                    'currency' => $this->settings->currency(),
                    'method' => $data['method'],
                    'reference' => $data['reference'] ?? null,
                    'paid_on' => $data['paid_on'],
                    'is_advance' => $fee === null,
                    'notes' => $data['notes'] ?? null,
                    'request_id' => $data['request_id'],
                    'recorded_by' => $context->user->id,
                ])->save();

                if ($fee !== null) {
                    $locked = ClientFee::query()->whereKey($fee->id)->lockForUpdate()->firstOrFail();
                    if ($locked->status !== FeeStatus::Issued) {
                        ApiAbort::with(__('finance.errors.fee_not_issued'), 'fee_not_issued', 409);
                    }
                    $this->allocate($payment, $locked, min($amount, $locked->balanceMinor()));
                }

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            // The same request arrived twice at the same moment: the first one stands.
            return [$this->access->payments($context)->where('request_id', $data['request_id'])->firstOrFail(), false];
        }

        $this->audit->record($context->organization, $context->user, FinanceAuditType::PaymentRecorded, 'payment', $payment->uuid, [
            'receipt_number' => $payment->receipt_number,
            'amount_minor' => $payment->amount_minor,
            'allocated_minor' => $payment->allocated_minor,
            'fee' => $fee?->uuid,
            'client' => $client->uuid,
            'method' => $payment->method->value,
        ]);
        if ($case !== null) {
            $this->timeline->log($case, CaseActivityType::FeeRecorded, $context->user, ['kind' => 'payment_recorded', 'number' => $payment->receipt_number], false);
        }
        $this->notices->paymentReceived($payment);

        return [$payment, true];
    }

    public function void(PracticeContext $context, ClientPayment $payment, string $reason): ClientPayment
    {
        DB::transaction(function () use ($context, $payment, $reason) {
            $locked = ClientPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->isVoided()) {
                ApiAbort::with(__('finance.errors.payment_voided'), 'payment_voided', 409);
            }
            $feeIds = $locked->allocations()->pluck('fee_id')->unique()->all();
            $fees = ClientFee::query()->whereIn('id', $feeIds)->lockForUpdate()->get();
            $locked->allocations()->delete();
            $locked->forceFill([
                'allocated_minor' => 0,
                'voided_at' => now(),
                'void_reason' => trim($reason),
                'voided_by' => $context->user->id,
            ])->save();
            foreach ($fees as $fee) {
                $this->fees->refreshPaid($fee);
            }
        });
        $payment->refresh();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::PaymentVoided, 'payment', $payment->uuid, [
            'receipt_number' => $payment->receipt_number, 'amount_minor' => $payment->amount_minor,
        ]);

        return $payment;
    }

    /** Uses the client's advance (oldest payments first) against a fee. Returns what was applied. */
    public function applyAdvance(PracticeContext $context, ClientFee $fee, ?int $amount = null): int
    {
        $applied = DB::transaction(function () use ($context, $fee, $amount) {
            $locked = ClientFee::query()->whereKey($fee->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FeeStatus::Issued) {
                ApiAbort::with(__('finance.errors.fee_not_issued'), 'fee_not_issued', 409);
            }
            $want = min($amount ?? $locked->balanceMinor(), $locked->balanceMinor());
            $applied = 0;
            $payments = $this->access->payments($context)->where('client_id', $locked->client_id)->whereNull('voided_at')
                ->whereColumn('allocated_minor', '<', 'amount_minor')->orderBy('paid_on')->orderBy('id')->lockForUpdate()->get();
            foreach ($payments as $payment) {
                if ($applied >= $want) {
                    break;
                }
                $part = min($payment->unallocatedMinor(), $want - $applied);
                if ($part > 0) {
                    $this->allocate($payment, $locked, $part);
                    $applied += $part;
                }
            }

            return $applied;
        });
        if ($applied === 0) {
            ApiAbort::with(__('finance.errors.no_advance'), 'no_advance', 409);
        }
        $fee->refresh();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::AdvanceApplied, 'fee', $fee->uuid, [
            'number' => $fee->number, 'applied_minor' => $applied,
        ]);

        return $applied;
    }

    /** What the client has paid that no fee has used yet. */
    public function advanceBalance(PracticeContext $context, Client $client): int
    {
        return (int) $this->access->payments($context)->where('client_id', $client->id)->whereNull('voided_at')
            ->selectRaw('COALESCE(SUM(amount_minor - allocated_minor), 0) AS advance')->value('advance');
    }

    private function allocate(ClientPayment $payment, ClientFee $fee, int $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        $payment->allocations()->forceCreate(['fee_id' => $fee->id, 'amount_minor' => $amount]);
        $payment->forceFill(['allocated_minor' => $payment->allocated_minor + $amount])->save();
        $this->fees->refreshPaid($fee);
    }

    /** @param  array<string, mixed>  $data */
    private function looksRepeated(PracticeContext $context, Client $client, array $data, int $amount): bool
    {
        return $this->access->payments($context)->where('client_id', $client->id)->whereNull('voided_at')
            ->where('amount_minor', $amount)
            ->whereDate('paid_on', $data['paid_on'])
            ->where('method', $data['method'])
            ->where(fn ($q) => empty($data['reference']) ? $q->whereNull('reference') : $q->where('reference', $data['reference']))
            ->where('created_at', '>=', CarbonImmutable::now()->subMinutes(2))
            ->exists();
    }
}

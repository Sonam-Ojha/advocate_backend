<?php

namespace App\Services\Finance;

use App\Enums\CaseActivityType;
use App\Enums\FeeStatus;
use App\Enums\FinanceAuditType;
use App\Models\Client;
use App\Models\ClientFee;
use App\Models\LegalCase;
use App\Services\Practice\CaseActivityLogger;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Client fee records, i.e. invoices to clients (Phase 13).
 *
 *   draft ──issue──▶ issued ──cancel (nothing paid)──▶ cancelled
 *
 * A draft has no number and is not owed. Issuing gives it the next number of
 * the practice (or a number typed by hand, unique in the practice), an issue
 * date and a due date. Whether an issued fee is unpaid, partly paid, paid or
 * overdue is computed from its amounts and due date (ClientFee::paymentStatus);
 * `paid_minor` is changed only by ClientPayments. Totals are integer minor
 * units (FeeMath). Every change is audited.
 */
class ClientFees
{
    public function __construct(
        private readonly FinanceAccess $access,
        private readonly PracticeAccess $practice,
        private readonly FinanceSettings $settings,
        private readonly FinanceAuditLog $audit,
        private readonly CaseActivityLogger $timeline,
        private readonly FeeNotices $notices,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated (FeeController::rules)
     */
    public function create(PracticeContext $context, array $data): ClientFee
    {
        $client = $this->practice->findClient($context, (string) $data['client']);
        $case = $this->caseFor($context, $client, $data['case'] ?? null);
        $totals = $this->totals($data);
        // "Save and issue" is one step for the advocate: what would stop the issue is checked before anything is saved.
        if ($data['issue'] ?? false) {
            if ($totals['total_minor'] <= 0) {
                throw ValidationException::withMessages(['items' => __('finance.errors.fee_empty')]);
            }
            $number = trim((string) ($data['number'] ?? ''));
            if ($number !== '' && ClientFee::query()->where('organization_id', $context->organization->id)->where('number', $number)->exists()) {
                throw ValidationException::withMessages(['number' => __('finance.errors.number_taken')]);
            }
        }

        $fee = DB::transaction(function () use ($context, $client, $case, $data, $totals) {
            $fee = new ClientFee;
            $fee->forceFill([
                'organization_id' => $context->organization->id,
                'client_id' => $client->id,
                'case_id' => $case?->id,
                'advocate_id' => $context->user->id,
                'created_by' => $context->user->id,
                'title' => trim((string) $data['title']),
                'fee_type' => $data['fee_type'],
                'status' => FeeStatus::Draft,
                'currency' => $this->settings->currency(),
                'tax_basis_points' => $this->basisPoints($data['tax_percent'] ?? 0),
                'due_date' => $data['due_date'] ?? null,
                'issue_date' => $data['issue_date'] ?? null,
                'notes' => $data['notes'] ?? null,
                'private_notes' => $data['private_notes'] ?? null,
                ...$this->amounts($totals),
            ])->save();
            $this->writeItems($fee, $data['items'], $totals['amounts']);

            return $fee;
        });
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FeeCreated, 'fee', $fee->uuid, [
            'total_minor' => $fee->total_minor, 'client' => $client->uuid, 'case' => $case?->uuid,
        ]);

        if ($data['issue'] ?? false) {
            $fee = $this->issue($context, $fee, $data['number'] ?? null);
        }

        return $fee;
    }

    /**
     * @param  array<string, mixed>  $data  validated
     */
    public function update(PracticeContext $context, ClientFee $fee, array $data): ClientFee
    {
        if ($fee->status === FeeStatus::Cancelled) {
            ApiAbort::with(__('finance.errors.fee_cancelled'), 'fee_cancelled', 409);
        }
        $before = $fee->total_minor;

        DB::transaction(function () use ($context, $fee, $data) {
            $fee = ClientFee::query()->whereKey($fee->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('case', $data)) {
                $fee->case_id = $this->caseFor($context, $fee->client, $data['case'])?->id;
            }
            if (array_key_exists('items', $data) || array_key_exists('discount_minor', $data) || array_key_exists('tax_percent', $data)) {
                $lines = $data['items'] ?? $fee->items()->orderBy('position')->get()->map(fn ($item) => [
                    'description' => $item->description, 'quantity' => $item->quantity_hundredths / 100, 'rate_minor' => $item->rate_minor,
                ])->all();
                $merged = [
                    'items' => $lines,
                    'discount_minor' => $data['discount_minor'] ?? $fee->discount_minor,
                    'tax_percent' => $data['tax_percent'] ?? $fee->tax_basis_points / 100,
                ];
                $totals = $this->totals($merged);
                // Money already received can never exceed what the fee asks for.
                if ($totals['total_minor'] < $fee->paid_minor) {
                    throw ValidationException::withMessages(['items' => __('finance.errors.total_below_paid')]);
                }
                $fee->forceFill([...$this->amounts($totals), 'tax_basis_points' => $this->basisPoints($merged['tax_percent'])]);
                $fee->items()->delete();
                $this->writeItems($fee, $lines, $totals['amounts']);
            }
            foreach (['title', 'fee_type', 'due_date', 'notes', 'private_notes'] as $field) {
                if (array_key_exists($field, $data)) {
                    $fee->{$field} = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                }
            }
            if (array_key_exists('issue_date', $data) && $data['issue_date'] !== null) {
                $fee->issue_date = $data['issue_date'];
            }
            $fee->save();
        });
        $fee->refresh();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FeeUpdated, 'fee', $fee->uuid, [
            'total_before_minor' => $before, 'total_minor' => $fee->total_minor, 'fields' => array_keys($data),
        ]);

        return $fee;
    }

    public function issue(PracticeContext $context, ClientFee $fee, ?string $customNumber = null): ClientFee
    {
        $today = $this->access->today($context);

        DB::transaction(function () use ($context, $fee, $customNumber, $today) {
            $locked = ClientFee::query()->whereKey($fee->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FeeStatus::Draft) {
                ApiAbort::with(__('finance.errors.fee_not_draft'), 'fee_not_draft', 409);
            }
            if ($locked->total_minor <= 0) {
                throw ValidationException::withMessages(['items' => __('finance.errors.fee_empty')]);
            }
            $number = $customNumber !== null ? trim($customNumber) : '';
            if ($number !== '') {
                if (ClientFee::query()->where('organization_id', $locked->organization_id)->where('number', $number)->exists()) {
                    throw ValidationException::withMessages(['number' => __('finance.errors.number_taken')]);
                }
            } else {
                $number = $this->settings->takeInvoiceNumber($context->organization);
            }
            $issueDate = $locked->issue_date?->toDateString() ?? $today;
            $due = $locked->due_date?->toDateString()
                ?? CarbonImmutable::parse($issueDate)->addDays($this->settings->for($context->organization)->default_due_days)->toDateString();
            $locked->forceFill([
                'number' => $number,
                'status' => FeeStatus::Issued,
                'issue_date' => $issueDate,
                'due_date' => max($due, $issueDate),
                'issued_at' => now(),
            ])->save();
        });
        $fee->refresh();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FeeIssued, 'fee', $fee->uuid, [
            'number' => $fee->number, 'total_minor' => $fee->total_minor, 'due_date' => $fee->due_date?->toDateString(),
        ]);
        if ($fee->legalCase !== null) {
            $this->timeline->log($fee->legalCase, CaseActivityType::FeeRecorded, $context->user, ['kind' => 'fee_issued', 'number' => $fee->number], false);
        }
        $this->notices->invoiceIssued($fee);

        return $fee;
    }

    public function cancel(PracticeContext $context, ClientFee $fee, string $reason): ClientFee
    {
        DB::transaction(function () use ($fee, $reason) {
            $locked = ClientFee::query()->whereKey($fee->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== FeeStatus::Issued) {
                ApiAbort::with(__('finance.errors.fee_not_issued'), 'fee_not_issued', 409);
            }
            if ($locked->paid_minor > 0) {
                ApiAbort::with(__('finance.errors.fee_has_payments'), 'fee_has_payments', 409);
            }
            $locked->forceFill(['status' => FeeStatus::Cancelled, 'cancelled_at' => now(), 'cancel_reason' => trim($reason)])->save();
        });
        $fee->refresh();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FeeCancelled, 'fee', $fee->uuid, [
            'number' => $fee->number, 'total_minor' => $fee->total_minor,
        ]);

        return $fee;
    }

    /** Only a draft is deleted; an issued fee is cancelled, so its number is never reused silently. */
    public function delete(PracticeContext $context, ClientFee $fee): void
    {
        if ($fee->status !== FeeStatus::Draft) {
            ApiAbort::with(__('finance.errors.fee_not_draft'), 'fee_not_draft', 409);
        }
        $this->audit->record($context->organization, $context->user, FinanceAuditType::FeeDeleted, 'fee', $fee->uuid, ['total_minor' => $fee->total_minor]);
        $fee->delete();
    }

    /** `paid_minor` = what non-voided payments have allocated to the fee. Call inside the payment's transaction. */
    public function refreshPaid(ClientFee $fee): void
    {
        $paid = (int) DB::table('client_payment_allocations')
            ->join('client_payments', 'client_payments.id', '=', 'client_payment_allocations.payment_id')
            ->where('client_payment_allocations.fee_id', $fee->id)
            ->whereNull('client_payments.voided_at')
            ->sum('client_payment_allocations.amount_minor');
        $fee->forceFill(['paid_minor' => $paid])->save();
    }

    private function caseFor(PracticeContext $context, Client $client, mixed $uuid): ?LegalCase
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }
        $case = $this->practice->findCase($context, (string) $uuid);
        if (! $case->clients()->whereKey($client->id)->exists()) {
            throw ValidationException::withMessages(['case' => __('finance.errors.case_not_of_client')]);
        }

        return $case;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{subtotal_minor: int, discount_minor: int, tax_minor: int, total_minor: int, amounts: array<int, int>}
     */
    private function totals(array $data): array
    {
        $max = (int) config('legalworkspace.finance.max_amount_minor');
        $lines = [];
        foreach ((array) $data['items'] as $index => $item) {
            $quantity = FeeMath::hundredths($item['quantity'] ?? 1);
            if ($quantity === null || $quantity <= 0) {
                throw ValidationException::withMessages(["items.{$index}.quantity" => __('finance.errors.quantity')]);
            }
            $lines[] = ['quantity_hundredths' => $quantity, 'rate_minor' => (int) $item['rate_minor']];
        }
        $totals = FeeMath::totals($lines, (int) ($data['discount_minor'] ?? 0), $this->basisPoints($data['tax_percent'] ?? 0));
        if ((int) ($data['discount_minor'] ?? 0) > $totals['subtotal_minor']) {
            throw ValidationException::withMessages(['discount_minor' => __('finance.errors.discount_too_large')]);
        }
        if ($totals['total_minor'] > $max) {
            throw ValidationException::withMessages(['items' => __('finance.errors.amount_too_large')]);
        }

        return $totals;
    }

    /** @param  array<string, mixed>  $totals */
    private function amounts(array $totals): array
    {
        return array_intersect_key($totals, array_flip(['subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor']));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, int>  $amounts
     */
    private function writeItems(ClientFee $fee, array $items, array $amounts): void
    {
        foreach (array_values($items) as $position => $item) {
            $fee->items()->create([
                'description' => trim((string) $item['description']),
                'quantity_hundredths' => FeeMath::hundredths($item['quantity'] ?? 1),
                'rate_minor' => (int) $item['rate_minor'],
                'amount_minor' => $amounts[$position],
                'position' => $position,
            ]);
        }
    }

    private function basisPoints(mixed $percent): int
    {
        return (int) (FeeMath::hundredths($percent) ?? 0);
    }
}

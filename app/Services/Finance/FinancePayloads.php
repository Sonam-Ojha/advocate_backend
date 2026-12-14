<?php

namespace App\Services\Finance;

use App\Enums\FeePaymentStatus;
use App\Enums\FeeStatus;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\FinanceCustomCategory;
use App\Models\FinanceEntry;
use App\Models\FinanceEntryFile;

/** API shapes of fees, payments and entries (Phase 13). Internal ids and storage paths never leave here. */
class FinancePayloads
{
    public function __construct(private readonly FeeNotices $notices) {}

    public function fee(ClientFee $fee, string $today, bool $detail = false, bool $canManage = false, int $clientAdvance = 0): array
    {
        $status = $fee->paymentStatus($today);
        $payload = [
            'uuid' => $fee->uuid,
            'number' => $fee->number,
            'title' => $fee->title,
            'fee_type' => $fee->fee_type->value,
            'status' => $fee->status->value,
            'payment_status' => $status?->value,
            'currency' => $fee->currency,
            'subtotal_minor' => $fee->subtotal_minor,
            'discount_minor' => $fee->discount_minor,
            'tax_minor' => $fee->tax_minor,
            'total_minor' => $fee->total_minor,
            'paid_minor' => $fee->paid_minor,
            'balance_minor' => $fee->status === FeeStatus::Issued ? $fee->balanceMinor() : 0,
            'issue_date' => $fee->issue_date?->toDateString(),
            'due_date' => $fee->due_date?->toDateString(),
            'client' => $fee->client ? ['uuid' => $fee->client->uuid, 'name' => $fee->client->name] : null,
            'case' => $fee->legalCase ? ['uuid' => $fee->legalCase->uuid, 'title' => $fee->legalCase->title] : null,
            'last_reminded_at' => $fee->last_reminded_at?->toIso8601String(),
            'created_at' => $fee->created_at?->toIso8601String(),
        ];
        if (! $detail) {
            return $payload;
        }
        $owing = $status !== null && $status !== FeePaymentStatus::Paid;

        return [
            ...$payload,
            'tax_percent' => $fee->tax_basis_points / 100,
            'notes' => $fee->notes,
            'private_notes' => $fee->private_notes,
            'cancel_reason' => $fee->cancel_reason,
            'items' => $fee->items->sortBy('position')->values()->map(fn ($item) => [
                'description' => $item->description,
                'quantity' => $item->quantity_hundredths / 100,
                'rate_minor' => $item->rate_minor,
                'amount_minor' => $item->amount_minor,
            ])->all(),
            'payments' => $fee->allocations()->with('payment')->orderBy('id')->get()
                ->filter(fn ($allocation) => $allocation->payment !== null && ! $allocation->payment->isVoided())
                ->map(fn ($allocation) => [
                    'uuid' => $allocation->payment->uuid,
                    'receipt_number' => $allocation->payment->receipt_number,
                    'paid_on' => $allocation->payment->paid_on->toDateString(),
                    'method' => $allocation->payment->method->value,
                    'amount_minor' => $allocation->amount_minor,
                ])->values()->all(),
            'client_advance_minor' => $clientAdvance,
            'client_reachable' => $this->notices->reachable($fee),
            'can' => [
                'edit' => $canManage && $fee->status !== FeeStatus::Cancelled,
                'issue' => $canManage && $fee->status === FeeStatus::Draft,
                'delete' => $canManage && $fee->status === FeeStatus::Draft,
                'cancel' => $canManage && $fee->status === FeeStatus::Issued && $fee->paid_minor === 0,
                'record_payment' => $canManage && $owing,
                'apply_advance' => $canManage && $owing && $clientAdvance > 0,
                'remind' => $canManage && $owing,
            ],
        ];
    }

    public function payment(ClientPayment $payment): array
    {
        return [
            'uuid' => $payment->uuid,
            'receipt_number' => $payment->receipt_number,
            'amount_minor' => $payment->amount_minor,
            'allocated_minor' => $payment->allocated_minor,
            'unallocated_minor' => $payment->unallocatedMinor(),
            'currency' => $payment->currency,
            'method' => $payment->method->value,
            'reference' => $payment->reference,
            'paid_on' => $payment->paid_on->toDateString(),
            'is_advance' => $payment->is_advance,
            'notes' => $payment->notes,
            'voided' => $payment->isVoided() ? ['at' => $payment->voided_at->toIso8601String(), 'reason' => $payment->void_reason] : null,
            'client' => $payment->client ? ['uuid' => $payment->client->uuid, 'name' => $payment->client->name] : null,
            'case' => $payment->legalCase ? ['uuid' => $payment->legalCase->uuid, 'title' => $payment->legalCase->title] : null,
            'allocations' => $payment->allocations->map(fn ($allocation) => [
                'fee' => $allocation->fee?->uuid,
                'number' => $allocation->fee?->number,
                'title' => $allocation->fee?->title,
                'amount_minor' => $allocation->amount_minor,
            ])->all(),
            'recorded_by' => $payment->recorder?->name,
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    public function entry(FinanceEntry $entry): array
    {
        return [
            'uuid' => $entry->uuid,
            'direction' => $entry->direction->value,
            'category' => $entry->category->value,
            'custom_category' => $entry->customCategory ? $this->category($entry->customCategory) : null,
            'entry_date' => $entry->entry_date->toDateString(),
            'amount_minor' => $entry->amount_minor,
            'currency' => $entry->currency,
            'description' => $entry->description,
            'party' => $entry->party,
            'method' => $entry->method?->value,
            'reference' => $entry->reference,
            'case' => $entry->legalCase ? ['uuid' => $entry->legalCase->uuid, 'title' => $entry->legalCase->title] : null,
            'client' => $entry->client ? ['uuid' => $entry->client->uuid, 'name' => $entry->client->name] : null,
            'files' => $entry->files->map(fn (FinanceEntryFile $file) => $this->file($file))->all(),
            'created_by' => $entry->author?->name,
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }

    public function file(FinanceEntryFile $file): array
    {
        return [
            'uuid' => $file->uuid,
            'name' => $file->original_name,
            'extension' => $file->extension,
            'mime_type' => $file->mime_type,
            'size_bytes' => $file->size_bytes,
        ];
    }

    public function category(FinanceCustomCategory $category): array
    {
        return [
            'uuid' => $category->uuid,
            'direction' => $category->direction->value,
            'name' => $category->name,
            'is_active' => $category->is_active,
        ];
    }
}

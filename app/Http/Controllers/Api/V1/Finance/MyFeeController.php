<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Http\Controllers\Controller;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Services\Finance\ClientFeeAccess;
use App\Services\Finance\FinanceDocuments;
use App\Services\Finance\FinanceExports;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client portal: my invoices and receipts (Phase 13). Read-only; scope in
 * ClientFeeAccess. The advocate's private notes are never returned.
 */
class MyFeeController extends Controller
{
    public function __construct(
        private readonly ClientFeeAccess $access,
        private readonly FinanceDocuments $documents,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $this->access->fees($user)->with(['legalCase', 'organization.owner'])
            ->orderByDesc('issue_date')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (ClientFee $fee) => $this->fee($fee)),
            'summary' => $this->access->summary($user),
        ]);
    }

    public function show(Request $request, string $fee): JsonResponse
    {
        $record = $this->access->findFee($request->user(), $fee)->load(['legalCase', 'organization.owner', 'items', 'allocations.payment']);

        return ApiResponse::success([
            ...$this->fee($record),
            'notes' => $record->notes,
            'subtotal_minor' => $record->subtotal_minor,
            'discount_minor' => $record->discount_minor,
            'tax_minor' => $record->tax_minor,
            'tax_percent' => $record->tax_basis_points / 100,
            'items' => $record->items->sortBy('position')->values()->map(fn ($item) => [
                'description' => $item->description,
                'quantity' => $item->quantity_hundredths / 100,
                'rate_minor' => $item->rate_minor,
                'amount_minor' => $item->amount_minor,
            ])->all(),
            'payments' => $record->allocations
                ->filter(fn ($allocation) => $allocation->payment !== null && ! $allocation->payment->isVoided())
                ->map(fn ($allocation) => [
                    'uuid' => $allocation->payment->uuid,
                    'receipt_number' => $allocation->payment->receipt_number,
                    'paid_on' => $allocation->payment->paid_on->toDateString(),
                    'method' => $allocation->payment->method->value,
                    'amount_minor' => $allocation->amount_minor,
                ])->values()->all(),
        ]);
    }

    public function pdf(Request $request, string $fee): Response
    {
        $record = $this->access->findFee($request->user(), $fee);

        return FinanceExports::file($this->documents->invoicePdf($record), 'application/pdf', 'invoice-'.$record->number.'.pdf', $request->boolean('inline'));
    }

    public function payments(Request $request): JsonResponse
    {
        $page = $this->access->payments($request->user())->with(['legalCase', 'allocations.fee'])
            ->orderByDesc('paid_on')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (ClientPayment $payment) => [
            'uuid' => $payment->uuid,
            'receipt_number' => $payment->receipt_number,
            'amount_minor' => $payment->amount_minor,
            'advance_minor' => $payment->unallocatedMinor(),
            'currency' => $payment->currency,
            'method' => $payment->method->value,
            'paid_on' => $payment->paid_on->toDateString(),
            'case' => $payment->legalCase ? ['uuid' => $payment->legalCase->uuid, 'title' => $payment->legalCase->title] : null,
            'invoices' => $payment->allocations->map(fn ($allocation) => $allocation->fee?->number)->filter()->values()->all(),
        ]));
    }

    public function receipt(Request $request, string $payment): Response
    {
        $record = $this->access->findPayment($request->user(), $payment);

        return FinanceExports::file($this->documents->receiptPdf($record), 'application/pdf', 'receipt-'.$record->receipt_number.'.pdf', $request->boolean('inline'));
    }

    /** @return array<string, mixed> */
    private function fee(ClientFee $fee): array
    {
        return [
            'uuid' => $fee->uuid,
            'number' => $fee->number,
            'title' => $fee->title,
            'fee_type' => $fee->fee_type->value,
            'payment_status' => $fee->paymentStatus($this->access->today($fee))?->value,
            'currency' => $fee->currency,
            'total_minor' => $fee->total_minor,
            'paid_minor' => $fee->paid_minor,
            'balance_minor' => $fee->balanceMinor(),
            'issue_date' => $fee->issue_date?->toDateString(),
            'due_date' => $fee->due_date?->toDateString(),
            'case' => $fee->legalCase ? ['uuid' => $fee->legalCase->uuid, 'title' => $fee->legalCase->title] : null,
            'practice' => $fee->organization?->name,
            'advocate' => $fee->organization?->owner?->name,
        ];
    }
}

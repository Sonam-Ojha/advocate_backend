<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\CsvExport;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Invoices;
use App\Services\Billing\PaymentPayloads;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin invoices (Phase 17 D12; docs/BILLING_AND_INVOICES.md): search, filters (payment status, issue date,
 * tax invoice or receipt), one invoice with its credit notes, the PDF and the CSV export. `admin:invoices.view|export`;
 * the export also re-authenticates. Invoices are never edited: corrections are credit notes (refunds).
 */
class InvoiceAdminController extends Controller
{
    public function __construct(
        private readonly Invoices $invoices,
        private readonly PaymentPayloads $payloads,
        private readonly BillingSettings $settings,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/invoices?status=&from=&to=&search=&tax_invoice= */
    public function index(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->with(['payment.refunds', 'user'])->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (Invoice $invoice) => [
            ...$this->invoices->present($invoice),
            'customer' => $this->payloads->person($invoice->user),
            'payment' => $invoice->payment === null ? null : ['uuid' => $invoice->payment->uuid, 'gateway' => $invoice->payment->gateway],
        ]));
    }

    /** GET /admin/invoices/{invoice} */
    public function show(string $invoice): JsonResponse
    {
        $record = Invoice::query()->with(['payment.refunds', 'user'])->where('uuid', $invoice)->firstOrFail();

        return ApiResponse::success([
            ...$this->invoices->present($record),
            'customer' => $this->payloads->person($record->user),
            'payment' => $record->payment === null ? null : $this->payloads->payment($record->payment),
        ]);
    }

    /** GET /admin/invoices/{invoice}/download */
    public function download(string $invoice): Response
    {
        $record = Invoice::query()->with('payment.refunds')->where('uuid', $invoice)->firstOrFail();

        return response($this->invoices->pdf($record), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$record->number.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** GET /admin/invoices/export — CSV (capped, formula guard); `invoices.export` + re-authentication. */
    public function export(Request $request): StreamedResponse
    {
        $this->adminAudit->record('invoices.exported', 'invoices', [], null, ['filters' => array_filter($request->only(['status', 'from', 'to', 'tax_invoice']))]);
        $rows = function () use ($request) {
            foreach ($this->filtered($request)->with(['payment', 'user'])->orderByDesc('id')->lazyById(500) as $invoice) {
                yield [
                    $invoice->number, $invoice->issued_at?->toIso8601String(), $invoice->billed_name,
                    $this->payloads->person($invoice->user)['email'] ?? null, $invoice->plan_name, $invoice->billing_cycle,
                    $invoice->base_minor, $invoice->discount_minor, $invoice->coupon_code, $invoice->tax_label, $invoice->tax_minor,
                    $invoice->amount_minor, $invoice->currency, $invoice->payment?->status->value, $invoice->transaction_reference,
                    $invoice->is_tax_invoice ? 'tax_invoice' : 'invoice_receipt',
                    $invoice->period_start?->toIso8601String(), $invoice->period_end?->toIso8601String(),
                ];
            }
        };

        return CsvExport::download('invoices', [
            'number', 'issued_at', 'billed_name', 'email', 'plan', 'billing_cycle', 'base_minor', 'discount_minor', 'coupon',
            'tax_label', 'tax_minor', 'amount_minor', 'currency', 'payment_status', 'transaction_reference', 'kind',
            'period_start', 'period_end',
        ], $rows());
    }

    /** @return Builder<Invoice> */
    private function filtered(Request $request): Builder
    {
        $data = validator($request->query(), [
            'status' => ['nullable', Rule::in(PaymentStatus::values())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'search' => ['nullable', 'string', 'max:100'],
            'tax_invoice' => ['nullable', 'boolean'],
        ])->validate();
        $tz = $this->settings->timezone();

        return Invoice::query()
            ->when($data['status'] ?? null, fn (Builder $q, $s) => $q->whereHas('payment', fn (Builder $p) => $p->where('status', $s)))
            ->when(isset($data['tax_invoice']), fn (Builder $q) => $q->where('is_tax_invoice', filter_var($data['tax_invoice'], FILTER_VALIDATE_BOOLEAN)))
            ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->where('issued_at', '>=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn (Builder $q, $d) => $q->where('issued_at', '<=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->endOfDay()->utc()))
            ->when(trim((string) ($data['search'] ?? '')) !== '', function (Builder $q) use ($data) {
                $term = trim((string) $data['search']);
                $q->where(fn (Builder $w) => $w->where('number', $term)->orWhere('transaction_reference', $term)
                    ->orWhereHas('user', fn (Builder $u) => Like::any($u, ['users.name', 'users.email', 'users.phone'], $term)));
            });
    }
}

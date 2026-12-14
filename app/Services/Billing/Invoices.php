<?php

namespace App\Services\Billing;

use App\Enums\RefundStatus;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use FPDF;
use Illuminate\Support\Str;

/**
 * Invoices (Phase 11; Phase 17 D12, docs/BILLING_AND_INVOICES.md): one per successful payment, numbered
 * `<prefix>-<year>-<running number>` and never changed afterwards. The PDF is drawn on request with FPDF (already used
 * for scans); its core fonts are Latin only, so the PDF is in English and names in other scripts are transliterated
 * (see KNOWN_ISSUES).
 *
 * Phase 17: seller and tax details come from the Super Admin's business and tax settings (BillingSettings::seller(),
 * taxLabel(), taxPercent(), invoicePrefix()) and are copied onto the invoice when it is issued (`seller_snapshot`), so a
 * later settings change never alters an issued invoice. While `tax_invoice_ready` is off (the default) the PDF is titled
 * "Invoice / payment receipt" and says "Not a GST tax invoice". The invoice shows the payment status and transaction
 * reference; refunds appear as credit notes (refund rows with their own number), never as edits.
 */
class Invoices
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly Money $money,
    ) {}

    public function issue(Payment $payment, Subscription $subscription): Invoice
    {
        $existing = Invoice::query()->where('payment_id', $payment->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $issuedAt = CarbonImmutable::now();
        $invoice = Invoice::query()->create([
            // Placeholder until the row has its id: the number is built from it.
            'number' => 'PENDING-'.Str::uuid()->toString(),
            'user_id' => $payment->user_id,
            'payment_id' => $payment->id,
            'billed_name' => mb_substr((string) $payment->user->name, 0, 160),
            'plan_name' => (string) ($payment->plan_snapshot['name'] ?? $payment->plan->name),
            'billing_cycle' => (string) ($payment->plan_snapshot['billing_cycle'] ?? $payment->plan->billing_cycle->value),
            'base_minor' => $payment->base_minor,
            'discount_minor' => $payment->discount_minor,
            'tax_minor' => $payment->tax_minor,
            'amount_minor' => $payment->amount_minor,
            'currency' => $payment->currency,
            'period_start' => $subscription->current_period_start,
            'period_end' => $subscription->ends_at,
            'issued_at' => $issuedAt,
            'transaction_reference' => $payment->gateway_payment_id ? mb_substr((string) $payment->gateway_payment_id, 0, 120) : null,
            'seller_snapshot' => $this->seller(),
            'tax_label' => $this->settings->taxLabel(),
            'tax_percent' => $this->settings->taxPercent(),
            'is_tax_invoice' => $this->settings->taxInvoiceReady(),
            'coupon_code' => $payment->coupon_code,
        ]);

        $year = $issuedAt->setTimezone($this->settings->timezone())->format('Y');
        $invoice->forceFill(['number' => sprintf('%s-%s-%06d', $this->settings->invoicePrefix(), $year, $invoice->id)])->save();

        return $invoice;
    }

    /**
     * The plan name follows the request's language when the payment is loaded (`with('payment')`);
     * the PDF and the stored invoice keep the default name.
     *
     * @return array<string, mixed>
     */
    public function present(Invoice $invoice): array
    {
        $payment = $invoice->relationLoaded('payment') ? $invoice->payment : null;
        $refunds = $payment !== null && $payment->relationLoaded('refunds') ? $payment->refunds : null;

        return [
            'uuid' => $invoice->uuid,
            'number' => $invoice->number,
            'title' => $invoice->is_tax_invoice ? 'tax_invoice' : 'invoice_receipt',
            'is_tax_invoice' => (bool) $invoice->is_tax_invoice,
            'billed_name' => $invoice->billed_name,
            'plan_name' => $payment?->planName() ?? $invoice->plan_name,
            'billing_cycle' => $invoice->billing_cycle,
            'base_minor' => $invoice->base_minor,
            'discount_minor' => $invoice->discount_minor,
            'coupon_code' => $invoice->coupon_code,
            'tax_minor' => $invoice->tax_minor,
            'tax_label' => $invoice->tax_label ?? $this->settings->taxLabel(),
            'tax_percent' => $invoice->tax_percent !== null ? (float) $invoice->tax_percent : null,
            'amount_minor' => $invoice->amount_minor,
            'currency' => $invoice->currency,
            'payment_status' => $payment?->status->value,
            'transaction_reference' => $invoice->transaction_reference,
            'period_start' => $invoice->period_start->toIso8601String(),
            'period_end' => $invoice->period_end->toIso8601String(),
            'issued_at' => $invoice->issued_at->toIso8601String(),
            'seller' => $this->sellerOf($invoice),
            'credit_notes' => $refunds === null ? [] : $refunds->filter(fn (PaymentRefund $r) => $r->status === RefundStatus::Succeeded)
                ->map(fn (PaymentRefund $r) => $this->presentCreditNote($r))->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentCreditNote(PaymentRefund $refund): array
    {
        return [
            'uuid' => $refund->uuid,
            'number' => $refund->credit_note_number,
            'type' => $refund->type,
            'amount_minor' => $refund->amount_minor,
            'currency' => $refund->currency,
            'status' => $refund->status->value,
            'succeeded_at' => $refund->succeeded_at?->toIso8601String(),
        ];
    }

    /**
     * Seller details for a new invoice (business and tax settings). `tax_id` is kept for older clients.
     *
     * @return array{name: string, address: ?string, state: ?string, gstin: ?string, tax_id: ?string}
     */
    public function seller(): array
    {
        $seller = $this->settings->seller();

        return [...$seller, 'tax_id' => $seller['gstin']];
    }

    /** @return array{name: string, address: ?string, state: ?string, gstin: ?string, tax_id: ?string} the details at issue time */
    private function sellerOf(Invoice $invoice): array
    {
        $snapshot = $invoice->seller_snapshot;
        if (! is_array($snapshot) || ! isset($snapshot['name'])) {
            return $this->seller(); // invoices issued before Phase 17
        }

        return [
            'name' => (string) $snapshot['name'],
            'address' => $snapshot['address'] ?? null,
            'state' => $snapshot['state'] ?? null,
            'gstin' => $snapshot['gstin'] ?? ($snapshot['tax_id'] ?? null),
            'tax_id' => $snapshot['gstin'] ?? ($snapshot['tax_id'] ?? null),
        ];
    }

    /** The invoice as PDF bytes. */
    public function pdf(Invoice $invoice): string
    {
        $invoice->loadMissing('payment.refunds');
        $seller = $this->sellerOf($invoice);
        $payment = $invoice->payment;
        $money = fn (int $minor) => $this->money->format($minor, $invoice->currency);

        $pdf = $this->document($invoice->is_tax_invoice ? 'Tax invoice '.$invoice->number : 'Invoice '.$invoice->number);
        $pdf->SetFont('Helvetica', 'B', 18);
        $pdf->Cell(0, 10, $invoice->is_tax_invoice ? 'TAX INVOICE' : 'Invoice / payment receipt', 0, 1);
        if (! $invoice->is_tax_invoice) {
            $pdf->SetFont('Helvetica', 'I', 9);
            $pdf->Cell(0, 5, 'Not a GST tax invoice', 0, 1);
        }
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell(0, 6, $this->latin('Invoice number: '.$invoice->number), 0, 1);
        $pdf->Cell(0, 6, $this->latin('Date: '.$this->date($invoice->issued_at)), 0, 1);
        if ($payment !== null) {
            $pdf->Cell(0, 6, $this->latin('Payment status: '.str_replace('_', ' ', $payment->status->value)), 0, 1);
        }
        if ($invoice->transaction_reference) {
            $pdf->Cell(0, 6, $this->latin('Transaction reference: '.$invoice->transaction_reference), 0, 1);
        }
        $pdf->Ln(4);

        $this->parties($pdf, $seller, $invoice->billed_name, (bool) $invoice->is_tax_invoice);

        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(124, 8, 'Description', 'B');
        $pdf->Cell(50, 8, 'Amount', 'B', 1, 'R');
        $pdf->SetFont('Helvetica', '', 10);

        $cycle = ucfirst(str_replace('_', '-', $invoice->billing_cycle));
        $pdf->Cell(124, 8, $this->latin("{$invoice->plan_name} ({$cycle} plan)"));
        $pdf->Cell(50, 8, $money($invoice->base_minor), 0, 1, 'R');
        $pdf->SetTextColor(90, 90, 90);
        $pdf->Cell(0, 6, $this->latin('Period: '.$this->date($invoice->period_start).' to '.$this->date($invoice->period_end)), 0, 1);
        $pdf->SetTextColor(0, 0, 0);

        if ($invoice->discount_minor > 0) {
            $pdf->Cell(124, 8, $this->latin($invoice->coupon_code ? 'Discount (incl. coupon '.$invoice->coupon_code.')' : 'Discount'));
            $pdf->Cell(50, 8, '- '.$money($invoice->discount_minor), 0, 1, 'R');
        }
        if ($invoice->tax_minor > 0) {
            $label = $invoice->tax_label ?: 'Tax';
            $percent = $invoice->tax_percent !== null ? ' ('.rtrim(rtrim(number_format((float) $invoice->tax_percent, 2, '.', ''), '0'), '.').'%)' : '';
            $pdf->Cell(124, 8, $this->latin($label.$percent));
            $pdf->Cell(50, 8, $money($invoice->tax_minor), 0, 1, 'R');
        }
        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->Cell(124, 10, 'Total paid ('.$invoice->currency.')', 'T');
        $pdf->Cell(50, 10, $money($invoice->amount_minor), 'T', 1, 'R');

        $credits = $payment?->refunds->filter(fn (PaymentRefund $r) => $r->status === RefundStatus::Succeeded) ?? collect();
        if ($credits->isNotEmpty()) {
            $pdf->Ln(4);
            $pdf->SetFont('Helvetica', 'B', 10);
            $pdf->Cell(0, 6, 'Credit notes (refunds)', 0, 1);
            $pdf->SetFont('Helvetica', '', 10);
            foreach ($credits as $refund) {
                $pdf->Cell(124, 7, $this->latin($refund->credit_note_number.' - '.$this->date($refund->succeeded_at)));
                $pdf->Cell(50, 7, '- '.$money($refund->amount_minor), 0, 1, 'R');
            }
        }

        return $pdf->Output('S');
    }

    /** A credit note for a succeeded refund (the original invoice stays as it was). */
    public function creditNotePdf(PaymentRefund $refund): string
    {
        $refund->loadMissing('payment.invoice');
        $invoice = $refund->payment->invoice;
        $seller = $invoice !== null ? $this->sellerOf($invoice) : $this->seller();

        $pdf = $this->document('Credit note '.$refund->credit_note_number);
        $pdf->SetFont('Helvetica', 'B', 18);
        $pdf->Cell(0, 10, 'Credit note', 0, 1);
        if ($invoice === null || ! $invoice->is_tax_invoice) {
            $pdf->SetFont('Helvetica', 'I', 9);
            $pdf->Cell(0, 5, 'Not a GST credit note', 0, 1);
        }
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell(0, 6, $this->latin('Credit note number: '.$refund->credit_note_number), 0, 1);
        $pdf->Cell(0, 6, $this->latin('Date: '.$this->date($refund->succeeded_at ?? $refund->requested_at)), 0, 1);
        if ($invoice !== null) {
            $pdf->Cell(0, 6, $this->latin('Against invoice: '.$invoice->number), 0, 1);
        }
        $pdf->Ln(4);
        $this->parties($pdf, $seller, (string) ($invoice?->billed_name ?? $refund->payment->user?->name), (bool) $invoice?->is_tax_invoice);

        $pdf->SetFont('Helvetica', 'B', 11);
        $pdf->Cell(124, 10, $this->latin(ucfirst($refund->type).' refund ('.$refund->currency.')'), 'T');
        $pdf->Cell(50, 10, $this->money->format($refund->amount_minor, $refund->currency), 'T', 1, 'R');

        return $pdf->Output('S');
    }

    private function document(string $title): FPDF
    {
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetCompression(false);
        $pdf->SetTitle($this->latin($title));
        $pdf->SetMargins(18, 18, 18);
        $pdf->AddPage();

        return $pdf;
    }

    /** @param  array{name: string, address: ?string, state: ?string, gstin: ?string}  $seller */
    private function parties(FPDF $pdf, array $seller, string $billedName, bool $taxInvoice): void
    {
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 6, 'From', 0, 1);
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell(0, 6, $this->latin($seller['name']), 0, 1);
        if ($seller['address']) {
            $pdf->MultiCell(0, 6, $this->latin($seller['address']));
        }
        if ($seller['state']) {
            $pdf->Cell(0, 6, $this->latin('State: '.$seller['state']), 0, 1);
        }
        if ($seller['gstin']) {
            $pdf->Cell(0, 6, $this->latin(($taxInvoice ? 'GSTIN: ' : 'Tax ID: ').$seller['gstin']), 0, 1);
        }
        $pdf->Ln(4);

        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 6, 'Billed to', 0, 1);
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Cell(0, 6, $this->latin($billedName), 0, 1);
        $pdf->Ln(6);
    }

    private function date(mixed $value): string
    {
        return $value === null ? '' : CarbonImmutable::instance($value)->setTimezone($this->settings->timezone())->format('d M Y');
    }

    /** FPDF core fonts are Windows-1252: anything else is transliterated or replaced. */
    private function latin(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '' : $converted;
    }
}

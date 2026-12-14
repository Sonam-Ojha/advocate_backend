<?php

namespace App\Services\Finance;

use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\Organization;
use App\Services\Billing\Money;
use App\Support\SimpleXlsx;
use FPDF;

/**
 * Printable finance documents (Phase 13): the invoice of a client fee, the
 * receipt of a payment, and the income / expense report as PDF and as an
 * Excel workbook. Generated on request and streamed (never stored).
 *
 * The PDFs use FPDF's built-in Latin fonts, like the subscription invoices of
 * Phase 11: text in Devanagari is not drawn (it becomes "?"). The Excel export
 * is Unicode. Labels are English on purpose: an invoice is a record both
 * sides, and a tax office, must be able to read the same way.
 */
class FinanceDocuments
{
    public function __construct(
        private readonly FinanceSettings $settings,
        private readonly Money $money,
    ) {}

    public function invoicePdf(ClientFee $fee): string
    {
        $fee->loadMissing(['items', 'client', 'legalCase', 'organization']);
        $settings = $this->settings->for($fee->organization);
        $money = fn (int $minor) => $this->money->format($minor, $fee->currency);

        $pdf = $this->page('Invoice '.($fee->number ?? 'draft'));
        $this->heading($pdf, $fee->number === null ? 'DRAFT INVOICE' : 'INVOICE', $fee->organization, $settings);
        $this->pairs($pdf, [
            'Invoice number' => $fee->number ?? 'Not issued yet',
            'Date' => $fee->issue_date?->format('d M Y') ?? '-',
            'Due date' => $fee->due_date?->format('d M Y') ?? '-',
        ]);
        $pdf->Ln(3);
        $this->label($pdf, 'Billed to');
        $this->line($pdf, (string) $fee->client?->name);
        if ($fee->legalCase !== null) {
            $this->line($pdf, 'Matter: '.$fee->legalCase->title.($fee->legalCase->case_number ? ' ('.$fee->legalCase->case_number.')' : ''));
        }
        $pdf->Ln(4);
        $this->label($pdf, $fee->title);

        $pdf->SetFont('Helvetica', 'B', 9);
        $pdf->Cell(94, 8, 'Description', 'B');
        $pdf->Cell(20, 8, 'Qty', 'B', 0, 'R');
        $pdf->Cell(30, 8, 'Rate', 'B', 0, 'R');
        $pdf->Cell(30, 8, 'Amount', 'B', 1, 'R');
        $pdf->SetFont('Helvetica', '', 9);
        foreach ($fee->items->sortBy('position') as $item) {
            $y = $pdf->GetY();
            $pdf->MultiCell(94, 6, $this->latin($item->description));
            $bottom = $pdf->GetY();
            $pdf->SetXY(112, $y);
            $pdf->Cell(20, 6, rtrim(rtrim(number_format($item->quantity_hundredths / 100, 2, '.', ''), '0'), '.'), 0, 0, 'R');
            $pdf->Cell(30, 6, $money($item->rate_minor), 0, 0, 'R');
            $pdf->Cell(30, 6, $money($item->amount_minor), 0, 1, 'R');
            $pdf->SetY(max($bottom, $pdf->GetY()));
        }
        $pdf->Ln(2);
        $this->total($pdf, 'Subtotal', $money($fee->subtotal_minor));
        if ($fee->discount_minor > 0) {
            $this->total($pdf, 'Discount', '- '.$money($fee->discount_minor));
        }
        if ($fee->tax_minor > 0) {
            $label = ($settings->tax_label ?: 'Tax').' ('.rtrim(rtrim(number_format($fee->tax_basis_points / 100, 2, '.', ''), '0'), '.').'%)';
            $this->total($pdf, $label, $money($fee->tax_minor));
        }
        $this->total($pdf, 'Total', $money($fee->total_minor), true);
        $this->total($pdf, 'Received', $money($fee->paid_minor));
        $this->total($pdf, 'Balance due', $money($fee->balanceMinor()), true);

        foreach (array_filter([$fee->notes, $settings->invoice_terms]) as $text) {
            $pdf->Ln(4);
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetTextColor(70, 70, 70);
            $pdf->MultiCell(0, 5, $this->latin((string) $text));
            $pdf->SetTextColor(0, 0, 0);
        }

        return $pdf->Output('S');
    }

    public function receiptPdf(ClientPayment $payment): string
    {
        $payment->loadMissing(['client', 'legalCase', 'organization', 'allocations.fee']);
        $settings = $this->settings->for($payment->organization);
        $money = fn (int $minor) => $this->money->format($minor, $payment->currency);

        $pdf = $this->page('Receipt '.$payment->receipt_number);
        $this->heading($pdf, $payment->isVoided() ? 'RECEIPT (VOID)' : 'RECEIPT', $payment->organization, $settings);
        $this->pairs($pdf, [
            'Receipt number' => $payment->receipt_number,
            'Date received' => $payment->paid_on->format('d M Y'),
            'Received from' => (string) $payment->client?->name,
            'Method' => $this->methodName($payment->method->value).($payment->reference ? ' ('.$payment->reference.')' : ''),
        ]);
        if ($payment->legalCase !== null) {
            $this->pairs($pdf, ['Matter' => $payment->legalCase->title]);
        }
        $pdf->Ln(4);
        $this->total($pdf, 'Amount received', $money($payment->amount_minor), true);
        foreach ($payment->allocations as $allocation) {
            $this->total($pdf, 'Applied to invoice '.($allocation->fee?->number ?? ''), $money($allocation->amount_minor));
        }
        if ($payment->unallocatedMinor() > 0) {
            $this->total($pdf, 'Held as advance', $money($payment->unallocatedMinor()));
        }
        if ($payment->isVoided()) {
            $pdf->Ln(4);
            $this->line($pdf, 'This receipt was cancelled on '.$payment->voided_at->format('d M Y').'.');
        }

        return $pdf->Output('S');
    }

    /** @param  array<string, mixed>  $report  FinanceExports::data() */
    public function reportPdf(array $report, Organization $organization): string
    {
        $currency = (string) $report['summary']['currency'];
        $money = fn (int $minor) => $this->money->format($minor, $currency);
        $settings = $this->settings->for($organization);

        $pdf = $this->page('Income and expense report');
        $this->heading($pdf, 'INCOME AND EXPENSE REPORT', $organization, $settings);
        $this->pairs($pdf, ['Period' => $report['summary']['from'].' to '.$report['summary']['to']]);
        $pdf->Ln(3);
        $s = $report['summary'];
        foreach ([
            'Client fees received' => $s['fee_income_minor'], 'Other income' => $s['other_income_minor'],
            'Total income' => $s['income_minor'], 'Total expenses' => $s['expense_minor'], 'Net earnings' => $s['net_minor'],
        ] as $label => $value) {
            $this->total($pdf, $label, ($value < 0 ? '- ' : '').$money(abs($value)), in_array($label, ['Total income', 'Net earnings'], true));
        }
        $this->total($pdf, 'Pending client payments (today)', $money($report['outstanding']['outstanding_minor']));
        $this->total($pdf, 'Of which overdue', $money($report['outstanding']['overdue_minor']));

        $this->table($pdf, 'Expenses by category', ['Category', 'Amount'], [130, 44],
            array_map(fn (array $row) => [$this->categoryName($row), $money($row['amount_minor'])], $s['expense_by_category']));
        $this->table($pdf, 'Month by month', ['Month', 'Income', 'Expenses', 'Net'], [54, 40, 40, 40],
            array_map(fn (array $m) => [$m['month'], $money($m['income_minor']), $money($m['expense_minor']), ($m['net_minor'] < 0 ? '- ' : '').$money(abs($m['net_minor']))], $report['monthly']));
        $this->table($pdf, 'Case-wise summary', ['Case', 'Received', 'Expenses', 'Pending'], [84, 30, 30, 30],
            array_map(fn (array $c) => [$c['case']['title'], $money($c['received_minor'] + $c['other_income_minor']), $money($c['expense_minor']), $money($c['pending_minor'])], $report['cases']));
        $this->table($pdf, 'Client-wise outstanding', ['Client', 'Billed', 'Received', 'Balance'], [84, 30, 30, 30],
            array_map(fn (array $c) => [$c['client']['name'], $money($c['billed_minor']), $money($c['paid_minor']), $money($c['balance_minor'])], $report['clients']));

        return $pdf->Output('S');
    }

    /** @param  array<string, mixed>  $report  FinanceExports::data() */
    public function reportXlsx(array $report): string
    {
        $s = $report['summary'];
        $amount = fn (int $minor) => round($minor / 100, 2);
        $book = new SimpleXlsx;
        $book->sheet('Summary', [
            ['Item', 'Amount ('.$s['currency'].')'],
            ['Period', $s['from'].' to '.$s['to']],
            ['Client fees received', $amount($s['fee_income_minor'])],
            ['Other income', $amount($s['other_income_minor'])],
            ['Total income', $amount($s['income_minor'])],
            ['Total expenses', $amount($s['expense_minor'])],
            ['Net earnings', $amount($s['net_minor'])],
            ['Pending client payments (today)', $amount($report['outstanding']['outstanding_minor'])],
            ['Of which overdue', $amount($report['outstanding']['overdue_minor'])],
            ['Advance held for clients', $amount($report['outstanding']['advance_minor'])],
        ], [38, 24]);
        $book->sheet('Monthly', [['Month', 'Income', 'Expenses', 'Net'], ...array_map(
            fn (array $m) => [$m['month'], $amount($m['income_minor']), $amount($m['expense_minor']), $amount($m['net_minor'])], $report['monthly'])], [14, 16, 16, 16]);
        $book->sheet('Payments received', [['Date', 'Receipt', 'Client', 'Case', 'Method', 'Reference', 'Amount', 'Advance part'], ...array_map(
            fn (array $p) => [$p['paid_on'], $p['receipt_number'], $p['client'], $p['case'], $p['method'], $p['reference'], $amount($p['amount_minor']), $amount($p['unallocated_minor'])],
            $report['payments'])], [12, 18, 28, 30, 14, 20, 14, 14]);
        foreach (['Other income' => 'income', 'Expenses' => 'expense'] as $name => $direction) {
            $book->sheet($name, [['Date', 'Category', 'Description', 'Paid to / received from', 'Case', 'Method', 'Reference', 'Amount'], ...array_map(
                fn (array $e) => [$e['entry_date'], $this->categoryName($e), $e['description'], $e['party'], $e['case'], $e['method'], $e['reference'], $amount($e['amount_minor'])],
                array_values(array_filter($report['entries'], fn (array $e) => $e['direction'] === $direction)))], [12, 20, 40, 26, 30, 14, 20, 14]);
        }
        $book->sheet('Expenses by category', [['Category', 'Amount'], ...array_map(
            fn (array $row) => [$this->categoryName($row), $amount($row['amount_minor'])], $s['expense_by_category'])], [30, 16]);
        $book->sheet('Case-wise', [['Case', 'Case number', 'Billed', 'Received', 'Other income', 'Expenses', 'Net', 'Pending today'], ...array_map(
            fn (array $c) => [$c['case']['title'], $c['case']['case_number'], $amount($c['billed_minor']), $amount($c['received_minor']), $amount($c['other_income_minor']),
                $amount($c['expense_minor']), $amount($c['net_minor']), $amount($c['pending_minor'])], $report['cases'])], [40, 20, 14, 14, 14, 14, 14, 14]);
        $book->sheet('Client outstanding', [['Client', 'Billed', 'Received against invoices', 'Balance', 'Overdue', 'Advance held', 'Oldest due date'], ...array_map(
            fn (array $c) => [$c['client']['name'], $amount($c['billed_minor']), $amount($c['paid_minor']), $amount($c['balance_minor']), $amount($c['overdue_minor']),
                $amount($c['advance_minor']), $c['oldest_due_date']], $report['clients'])], [34, 14, 22, 14, 14, 14, 16]);

        return $book->output();
    }

    /** @param  array<string, mixed>  $row */
    private function categoryName(array $row): string
    {
        return (string) ($row['custom_category'] ?? null ?: ucwords(str_replace('_', ' ', (string) $row['category'])));
    }

    private function methodName(string $method): string
    {
        return $method === 'upi' ? 'UPI' : ucfirst(str_replace('_', ' ', $method));
    }

    private function page(string $title): FPDF
    {
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetCompression(false);
        $pdf->SetTitle($this->latin($title));
        $pdf->SetMargins(18, 18, 18);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();

        return $pdf;
    }

    private function heading(FPDF $pdf, string $title, Organization $organization, $settings): void
    {
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->Cell(0, 9, $title, 0, 1);
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 6, $this->latin((string) ($settings->business_name ?: $organization->name)), 0, 1);
        $pdf->SetFont('Helvetica', '', 9);
        if ($settings->business_address) {
            $pdf->MultiCell(0, 5, $this->latin((string) $settings->business_address));
        }
        if ($settings->tax_id) {
            $pdf->Cell(0, 5, $this->latin(($settings->tax_label ?: 'Tax').' ID: '.$settings->tax_id), 0, 1);
        }
        $pdf->Ln(4);
    }

    /** @param  array<string, string>  $pairs */
    private function pairs(FPDF $pdf, array $pairs): void
    {
        foreach ($pairs as $label => $value) {
            $pdf->SetFont('Helvetica', '', 9);
            $pdf->SetTextColor(90, 90, 90);
            $pdf->Cell(42, 6, $this->latin($label));
            $pdf->SetTextColor(0, 0, 0);
            $pdf->Cell(0, 6, $this->latin($value), 0, 1);
        }
    }

    private function label(FPDF $pdf, string $text): void
    {
        $pdf->SetFont('Helvetica', 'B', 10);
        $pdf->Cell(0, 6, $this->latin($text), 0, 1);
    }

    private function line(FPDF $pdf, string $text): void
    {
        $pdf->SetFont('Helvetica', '', 9);
        $pdf->MultiCell(0, 5, $this->latin($text));
    }

    private function total(FPDF $pdf, string $label, string $value, bool $strong = false): void
    {
        $pdf->SetFont('Helvetica', $strong ? 'B' : '', $strong ? 10 : 9);
        $pdf->Cell(124, 7, $this->latin($label), $strong ? 'T' : 0);
        $pdf->Cell(50, 7, $this->latin($value), $strong ? 'T' : 0, 1, 'R');
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, int>  $widths
     * @param  array<int, array<int, string>>  $rows
     */
    private function table(FPDF $pdf, string $title, array $headers, array $widths, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $pdf->Ln(5);
        $this->label($pdf, $title);
        $pdf->SetFont('Helvetica', 'B', 9);
        foreach ($headers as $i => $header) {
            $pdf->Cell($widths[$i], 7, $header, 'B', $i === count($headers) - 1 ? 1 : 0, $i === 0 ? 'L' : 'R');
        }
        $pdf->SetFont('Helvetica', '', 9);
        foreach ($rows as $row) {
            foreach ($row as $i => $cell) {
                $text = $this->latin((string) $cell);
                // One line per row: a long name is cut, the figures never are.
                while ($i === 0 && $pdf->GetStringWidth($text) > $widths[$i] - 2 && strlen($text) > 4) {
                    $text = substr($text, 0, -4).'...';
                }
                $pdf->Cell($widths[$i], 6, $text, 0, $i === count($row) - 1 ? 1 : 0, $i === 0 ? 'L' : 'R');
            }
        }
    }

    private function latin(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        return $converted === false ? (preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '') : $converted;
    }
}

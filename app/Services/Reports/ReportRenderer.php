<?php

namespace App\Services\Reports;

use App\Services\Analytics\CsvExport;
use FPDF;

/**
 * Report files (Phase 17, D18): CSV (spreadsheet formula guard of the Phase 16 exports, row cap) or a plain table PDF drawn
 * with FPDF (already used for invoices; its core fonts are Latin only, so other scripts are transliterated or replaced).
 */
final class ReportRenderer
{
    /**
     * @param  list<string>  $header
     * @param  list<list<mixed>>  $rows
     */
    public function csv(array $header, array $rows): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, $header);
        foreach (array_slice($rows, 0, $this->maxRows()) as $row) {
            fputcsv($out, array_map([CsvExport::class, 'cell'], $row));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /**
     * @param  list<string>  $lines  lines under the title (period, generated at, labels)
     * @param  list<string>  $header
     * @param  list<list<mixed>>  $rows
     */
    public function pdf(string $title, array $lines, array $header, array $rows): string
    {
        $pdf = new FPDF('L', 'mm', 'A4');
        $pdf->SetAutoPageBreak(true, 12);
        $pdf->SetTitle($this->latin($title));
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', 'B', 14);
        $pdf->Cell(0, 9, $this->latin($title), 0, 1);
        $pdf->SetFont('Helvetica', '', 9);
        foreach ($lines as $line) {
            $pdf->Cell(0, 5, $this->latin($line), 0, 1);
        }
        $pdf->Ln(3);

        $columns = max(1, count($header));
        $width = 277 / $columns;
        $fit = fn (string $text) => $this->fit($pdf, $this->latin($text), $width - 2);
        $drawHeader = function () use ($pdf, $header, $width, $fit) {
            $pdf->SetFont('Helvetica', 'B', 7);
            foreach ($header as $column) {
                $pdf->Cell($width, 6, $fit($column), 'B');
            }
            $pdf->Ln();
            $pdf->SetFont('Helvetica', '', 7);
        };
        $drawHeader();
        foreach (array_slice($rows, 0, $this->maxRows()) as $row) {
            if ($pdf->GetY() > 190) {
                $pdf->AddPage();
                $drawHeader();
            }
            foreach (array_pad(array_values($row), $columns, null) as $i => $value) {
                if ($i >= $columns) {
                    break;
                }
                $text = is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? '');
                $pdf->Cell($width, 5, $fit($text), 0, 0, is_int($value) || is_float($value) ? 'R' : 'L');
            }
            $pdf->Ln();
        }
        if ($rows === []) {
            $pdf->Cell(0, 6, 'No rows for this period.', 0, 1);
        }

        return $pdf->Output('S');
    }

    private function fit(FPDF $pdf, string $text, float $width): string
    {
        if ($pdf->GetStringWidth($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $pdf->GetStringWidth($text.'...') > $width) {
            $text = substr($text, 0, -1);
        }

        return $text.'...';
    }

    private function latin(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);

        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '' : $converted;
    }

    private function maxRows(): int
    {
        return max(1, (int) config('legalworkspace.admin.export_max_rows', 10000));
    }
}

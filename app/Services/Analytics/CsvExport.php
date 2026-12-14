<?php

namespace App\Services\Analytics;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV downloads of the business analytics and expenses (Phase 17): at most `legalworkspace.admin.export_max_rows` rows, the
 * spreadsheet formula injection guard of the Phase 16 exports, `no-store`. The routes add `admin.reauth`.
 */
final class CsvExport
{
    /**
     * @param  list<string>  $header
     * @param  iterable<array<int, mixed>>  $rows
     */
    public static function download(string $name, array $header, iterable $rows): StreamedResponse
    {
        $max = max(1, (int) config('legalworkspace.admin.export_max_rows', 10000));

        return response()->streamDownload(function () use ($header, $rows, $max) {
            $out = fopen('php://output', 'w');
            fputcsv($out, $header);
            $n = 0;
            foreach ($rows as $row) {
                if (++$n > $max) {
                    break;
                }
                fputcsv($out, array_map([self::class, 'cell'], $row));
            }
            fclose($out);
        }, $name.'-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Spreadsheet formula injection guard (same rule as the admin audit export). */
    public static function cell(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value; // numbers (also negative ones) are not formulas
        }
        $text = is_bool($value) ? ($value ? '1' : '0') : (string) ($value ?? '');

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }
}

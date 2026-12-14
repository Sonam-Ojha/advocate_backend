<?php

namespace App\Enums;

/** File format of a scheduled report (Phase 17, D18). */
enum ReportFormat: string
{
    case Csv = 'csv';
    case Pdf = 'pdf';

    public function mime(): string
    {
        return $this === self::Csv ? 'text/csv; charset=UTF-8' : 'application/pdf';
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }
}

<?php

namespace App\Enums;

/** Broad area of law, used for filtering. The court's own case type is free text (cases.case_type). */
enum CaseCategory: string
{
    case Civil = 'civil';
    case Criminal = 'criminal';
    case Family = 'family';
    case Constitutional = 'constitutional';
    case Revenue = 'revenue';
    case Labour = 'labour';
    case Consumer = 'consumer';
    case Tax = 'tax';
    case Arbitration = 'arbitration';
    case Other = 'other';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

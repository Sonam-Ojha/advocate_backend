<?php

namespace App\Enums;

/** Income or expense (Phase 13). */
enum FinanceDirection: string
{
    case Income = 'income';
    case Expense = 'expense';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

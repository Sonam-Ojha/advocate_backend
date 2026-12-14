<?php

namespace App\Enums;

/**
 * Built-in categories of income and expense entries (Phase 13). A practice
 * adds its own in `finance_categories`; such an entry has the category
 * `custom` and a `custom_category_id`. Client fee income is not an entry: it
 * is read from the client payments.
 */
enum FinanceCategory: string
{
    case CourtFees = 'court_fees';
    case Documentation = 'documentation';
    case Travel = 'travel';
    case Clerk = 'clerk';
    case Office = 'office';
    case OtherExpense = 'other_expense';
    case Consultation = 'consultation';
    case OtherIncome = 'other_income';
    case Custom = 'custom';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }

    /** Custom categories carry their own direction. */
    public function direction(): ?FinanceDirection
    {
        return match ($this) {
            self::Consultation, self::OtherIncome => FinanceDirection::Income,
            self::Custom => null,
            default => FinanceDirection::Expense,
        };
    }

    /** @return array<int, string> */
    public static function valuesFor(FinanceDirection $direction): array
    {
        return array_values(array_map(
            fn (self $c) => $c->value,
            array_filter(self::cases(), fn (self $c) => $c->direction() === null || $c->direction() === $direction),
        ));
    }
}

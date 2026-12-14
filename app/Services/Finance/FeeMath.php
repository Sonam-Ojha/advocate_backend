<?php

namespace App\Services\Finance;

/**
 * Fee arithmetic in integer minor units (Phase 13): no floats are ever stored
 * or added. Quantities are hundredths (1.5 = 150), tax is basis points
 * (18% = 1800); halves round up.
 */
final class FeeMath
{
    public static function lineAmount(int $quantityHundredths, int $rateMinor): int
    {
        return intdiv($quantityHundredths * $rateMinor + 50, 100);
    }

    public static function tax(int $taxableMinor, int $basisPoints): int
    {
        return intdiv($taxableMinor * $basisPoints + 5000, 10000);
    }

    /**
     * @param  array<int, array{quantity_hundredths: int, rate_minor: int}>  $lines
     * @return array{subtotal_minor: int, discount_minor: int, tax_minor: int, total_minor: int, amounts: array<int, int>}
     */
    public static function totals(array $lines, int $discountMinor, int $taxBasisPoints): array
    {
        $amounts = array_map(fn (array $line) => self::lineAmount($line['quantity_hundredths'], $line['rate_minor']), $lines);
        $subtotal = array_sum($amounts);
        $discount = max(0, min($discountMinor, $subtotal));
        $tax = self::tax($subtotal - $discount, $taxBasisPoints);

        return [
            'subtotal_minor' => $subtotal,
            'discount_minor' => $discount,
            'tax_minor' => $tax,
            'total_minor' => $subtotal - $discount + $tax,
            'amounts' => array_values($amounts),
        ];
    }

    /** "1.5" / 1.5 / "2" → 150 / 150 / 200; null when it is not a number with at most two decimals. */
    public static function hundredths(mixed $value): ?int
    {
        if (! is_numeric($value) || ! preg_match('/^\d{1,7}(\.\d{1,2})?$/', (string) $value)) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', (string) $value), 2, '');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }
}

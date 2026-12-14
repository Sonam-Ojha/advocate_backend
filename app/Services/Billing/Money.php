<?php

namespace App\Services\Billing;

/** Formats minor units (paise) for notification text and invoices: "INR 1,499.00". */
class Money
{
    public function format(int $minor, string $currency): string
    {
        return strtoupper($currency).' '.number_format($minor / 100, 2, '.', ',');
    }
}

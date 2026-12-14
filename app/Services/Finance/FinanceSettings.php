<?php

namespace App\Services\Finance;

use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\FinanceSetting;
use App\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * A practice's invoice numbering and invoice details (Phase 13). Numbers are
 * taken inside the caller's transaction with the settings row locked, so two
 * invoices can never get the same number; a number already used (typed by
 * hand earlier) is skipped.
 */
class FinanceSettings
{
    public function for(Organization $organization): FinanceSetting
    {
        $settings = FinanceSetting::query()->where('organization_id', $organization->id)->first();
        if ($settings === null) {
            $settings = new FinanceSetting;
            $settings->forceFill([
                'organization_id' => $organization->id,
                'invoice_prefix' => (string) config('legalworkspace.finance.invoice_prefix', 'INV'),
                'receipt_prefix' => (string) config('legalworkspace.finance.receipt_prefix', 'RCT'),
                'default_due_days' => (int) config('legalworkspace.finance.default_due_days', 15),
                'reminder_days' => array_values((array) config('legalworkspace.finance.reminder_days', [3, 0])),
                'overdue_reminder_every' => (int) config('legalworkspace.finance.overdue_reminder_every', 7),
            ])->save();
            $settings->refresh();
        }

        return $settings;
    }

    public function present(FinanceSetting $settings, Organization $organization): array
    {
        return [
            'invoice_prefix' => $settings->invoice_prefix,
            'invoice_next_number' => $settings->invoice_next_number,
            'receipt_prefix' => $settings->receipt_prefix,
            'receipt_next_number' => $settings->receipt_next_number,
            'number_padding' => $settings->number_padding,
            'number_with_year' => $settings->number_with_year,
            'next_invoice_preview' => $this->format($settings->invoice_prefix, $settings->invoice_next_number, $settings),
            'next_receipt_preview' => $this->format($settings->receipt_prefix, $settings->receipt_next_number, $settings),
            'default_due_days' => $settings->default_due_days,
            'reminders_enabled' => $settings->reminders_enabled,
            'reminder_days' => array_values(array_map('intval', (array) $settings->reminder_days)),
            'overdue_reminder_every' => $settings->overdue_reminder_every,
            'business_name' => $settings->business_name,
            'business_name_default' => $organization->name,
            'business_address' => $settings->business_address,
            'tax_id' => $settings->tax_id,
            'tax_label' => $settings->tax_label,
            'invoice_terms' => $settings->invoice_terms,
            'currency' => $this->currency(),
        ];
    }

    public function currency(): string
    {
        return strtoupper((string) config('legalworkspace.finance.currency', 'INR'));
    }

    /** Call inside a transaction. */
    public function takeInvoiceNumber(Organization $organization): string
    {
        return $this->take($organization, 'invoice', fn (string $number) => ClientFee::query()
            ->where('organization_id', $organization->id)->where('number', $number)->exists());
    }

    /** Call inside a transaction. */
    public function takeReceiptNumber(Organization $organization): string
    {
        return $this->take($organization, 'receipt', fn (string $number) => ClientPayment::query()
            ->where('organization_id', $organization->id)->where('receipt_number', $number)->exists());
    }

    public function format(string $prefix, int $number, FinanceSetting $settings): string
    {
        $parts = array_filter([
            trim($prefix),
            $settings->number_with_year ? CarbonImmutable::now()->format('Y') : null,
            str_pad((string) $number, max(1, (int) $settings->number_padding), '0', STR_PAD_LEFT),
        ], fn ($part) => $part !== null && $part !== '');

        return implode('-', $parts);
    }

    /** @param  callable(string): bool  $taken */
    private function take(Organization $organization, string $kind, callable $taken): string
    {
        $this->for($organization);
        $settings = FinanceSetting::query()->where('organization_id', $organization->id)->lockForUpdate()->firstOrFail();
        $next = (int) $settings->{"{$kind}_next_number"};
        do {
            $number = $this->format((string) $settings->{"{$kind}_prefix"}, $next, $settings);
            $next++;
        } while ($taken($number));
        $settings->forceFill(["{$kind}_next_number" => $next])->save();

        return $number;
    }
}

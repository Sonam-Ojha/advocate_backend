<?php

namespace App\Models;

use App\Services\Billing\BillingSettings;
use Illuminate\Database\Eloquent\Model;

/**
 * Platform billing settings (one row, Phase 11): enforcement on / off, free
 * trial, grace days and reminder days. Missing values fall back to
 * config('legalworkspace.subscriptions'); read them through
 * App\Services\Billing\BillingSettings.
 */
class BillingSetting extends Model
{
    protected $guarded = ['id'];

    /** Phase 17: BillingSettings keeps the row for the request; any save makes the next read fresh. */
    protected static function booted(): void
    {
        $forget = function () {
            if (app()->bound('request')) {
                app('request')->attributes->remove(BillingSettings::MEMO);
            }
        };
        static::saved($forget);
        static::deleted($forget);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enforcement_enabled' => 'boolean',
            'trial_enabled' => 'boolean',
            'trial_days' => 'integer',
            'grace_days' => 'integer',
            'reminder_days' => 'array',
            // Phase 17 (free launch, proration).
            'free_launch_enabled' => 'boolean',
            'free_launch_entitlements' => 'array',
            'plans_visible' => 'boolean',
            'purchases_enabled' => 'boolean',
            'paid_mode_starts_at' => 'datetime',
            'paid_mode_notice_days' => 'array',
            'free_launch_ended_at' => 'datetime',
            // Phase 17 group B (invoices, tax, reminders).
            'tax_percent' => 'decimal:2',
            'tax_invoice_ready' => 'boolean',
            'after_expiry_days' => 'array',
            'reminder_channels' => 'array',
        ];
    }
}

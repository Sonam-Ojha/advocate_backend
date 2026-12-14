<?php

namespace App\Console\Commands;

use App\Services\Billing\PaymentReconciliation;
use Illuminate\Console\Command;

/**
 * Daily payment reconciliation (Phase 17 D8, docs/PAYMENT_ARCHITECTURE.md): asks the configured gateway about the
 * payments of the last days (the mock sandbox in development; no real gateway is configured) and records matched /
 * mismatch. A payment the gateway reports paid while a webhook was missed is applied through the webhook path. Safe to
 * run again.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'legalworkspace:reconcile-payments {--days= : Payments created in the last N days (default: BILLING_RECONCILIATION_DAYS)}';

    protected $description = 'Compare recent payments with the payment gateway and record the reconciliation status';

    public function handle(PaymentReconciliation $reconciliation): int
    {
        $days = (int) ($this->option('days') ?: config('legalworkspace.subscriptions.reconciliation_days', 3));
        $totals = $reconciliation->run(max(1, min(31, $days)));
        $this->info("Checked {$totals['checked']} payment(s): {$totals['matched']} matched, {$totals['recovered']} recovered, {$totals['mismatch']} mismatch, {$totals['unavailable']} gateway unavailable.");

        return self::SUCCESS;
    }
}

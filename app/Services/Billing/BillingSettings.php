<?php

namespace App\Services\Billing;

use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Enums\ProrationPolicy;
use App\Models\BillingSetting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Billing settings (Phase 11): the Super Admin's saved values
 * (billing_settings, one row) ?? config('legalworkspace.subscriptions').
 */
class BillingSettings
{
    /** Request attribute holding the row for the rest of the request (cleared whenever the row is saved). */
    public const MEMO = 'legalworkspace.billing_settings_row';

    public function row(): BillingSetting
    {
        $request = app()->bound('request') ? app('request') : null;
        $memo = $request?->attributes->get(self::MEMO);
        if ($memo instanceof BillingSetting) {
            return $memo;
        }
        $row = BillingSetting::query()->first() ?? new BillingSetting;
        $request?->attributes->set(self::MEMO, $row);

        return $row;
    }

    /** While this is off every advocate keeps full access, whatever their subscription. */
    public function enforcement(): bool
    {
        return (bool) ($this->row()->enforcement_enabled ?? config('legalworkspace.subscriptions.enforcement'));
    }

    public function trialEnabled(): bool
    {
        return $this->trialDays() > 0
            && (bool) ($this->row()->trial_enabled ?? config('legalworkspace.subscriptions.trial.enabled'));
    }

    /** Phase 17: the platform switch alone (a plan may set its own trial length). */
    public function trialSwitchOn(): bool
    {
        return (bool) ($this->row()->trial_enabled ?? config('legalworkspace.subscriptions.trial.enabled'));
    }

    public function trialDays(): int
    {
        return max(0, (int) ($this->row()->trial_days ?? config('legalworkspace.subscriptions.trial.days')));
    }

    public function graceDays(): int
    {
        return max(0, (int) ($this->row()->grace_days ?? config('legalworkspace.subscriptions.grace_days')));
    }

    /** @return array<int, int> days before expiry (0 = the expiry date), largest first */
    public function reminderDays(): array
    {
        $days = $this->row()->reminder_days ?? config('legalworkspace.subscriptions.reminder_days');
        // Phase 17 D11: 0 = on the expiry date.
        $days = array_values(array_unique(array_filter(array_map('intval', (array) $days), fn (int $d) => $d >= 0 && $d <= 365)));
        rsort($days);

        return $days;
    }

    public function timezone(): string
    {
        return (string) config('legalworkspace.subscriptions.timezone', 'UTC');
    }

    public function currency(): string
    {
        return strtoupper((string) config('legalworkspace.subscriptions.currency', 'INR'));
    }

    /** Phase 17 group B: the saved tax percent (business and tax settings) ?? config; 0 until the owner sets it. */
    public function taxPercent(): float
    {
        $saved = $this->row()->tax_percent;

        return max(0.0, (float) ($saved ?? config('legalworkspace.subscriptions.invoice.tax_percent', 0)));
    }

    /** Whole calendar days from today until the date, in the billing timezone (negative = past). */
    public function daysUntil(CarbonInterface $date, ?CarbonInterface $now = null): int
    {
        $tz = $this->timezone();
        $today = CarbonImmutable::instance($now ?? now())->setTimezone($tz)->startOfDay();
        $day = CarbonImmutable::instance($date)->setTimezone($tz)->startOfDay();

        return (int) round($today->diffInDays($day, false));
    }

    /** The date as people read it (billing timezone), for notification text. */
    public function displayDate(CarbonInterface $date): string
    {
        return CarbonImmutable::instance($date)->setTimezone($this->timezone())->format('d/m/Y');
    }

    // ── Phase 17 group A: free launch, purchases, proration (docs/SUBSCRIPTION_MANAGEMENT.md) ──

    /** The saved switch (free launch can be on while a paid-mode date is set; see freeLaunchActive()). */
    public function freeLaunchEnabled(): bool
    {
        return (bool) ($this->row()->free_launch_enabled ?? config('legalworkspace.subscriptions.free_launch.enabled'));
    }

    /** Free launch applies now: switched on and the paid-mode start (if any) not reached yet. */
    public function freeLaunchActive(?CarbonInterface $now = null): bool
    {
        if (! $this->freeLaunchEnabled()) {
            return false;
        }
        $start = $this->paidModeStartsAt();

        return $start === null || CarbonImmutable::instance($now ?? now())->lt($start);
    }

    /**
     * Entitlements during free launch: features (empty = every feature) and limits (missing = no limit).
     *
     * @return array{features: array<int, string>, limits: array<string, ?int>}
     */
    public function freeLaunchEntitlements(): array
    {
        $saved = (array) ($this->row()->free_launch_entitlements ?? []);
        $features = array_values(array_intersect(PlanFeature::values(), (array) ($saved['features'] ?? [])));
        $limits = [];
        foreach (PlanLimit::values() as $key) {
            $value = $saved['limits'][$key] ?? null;
            $limits[$key] = $value === null ? null : (int) $value;
        }

        return ['features' => $features === [] ? PlanFeature::values() : $features, 'limits' => $limits];
    }

    /** @return array{features: array<int, string>, limits: array<string, int>} as saved (empty = everything) */
    public function freeLaunchEntitlementsSaved(): array
    {
        $saved = (array) ($this->row()->free_launch_entitlements ?? []);

        return [
            'features' => array_values((array) ($saved['features'] ?? [])),
            'limits' => array_filter((array) ($saved['limits'] ?? []), fn ($v) => $v !== null),
        ];
    }

    /** Whether advocates see paid plans (group B's checkout and the plans list read this). */
    public function plansVisible(): bool
    {
        return (bool) ($this->row()->plans_visible ?? config('legalworkspace.subscriptions.free_launch.plans_visible', true));
    }

    /**
     * Whether purchases may start. Group B's checkout must refuse (`purchases_disabled`) when this is false; it is false
     * while plans are hidden too.
     */
    public function purchasesEnabled(): bool
    {
        return $this->plansVisible()
            && (bool) ($this->row()->purchases_enabled ?? config('legalworkspace.subscriptions.free_launch.purchases_enabled', true));
    }

    public function paidModeStartsAt(): ?CarbonImmutable
    {
        $value = $this->row()->paid_mode_starts_at;

        return $value === null ? null : CarbonImmutable::instance($value);
    }

    /** @return array<int, int> days before the paid-mode start on which a notice is sent, largest first */
    public function paidModeNoticeDays(): array
    {
        $days = $this->row()->paid_mode_notice_days ?? config('legalworkspace.subscriptions.free_launch.notice_days', [30, 7, 1]);
        $days = array_values(array_unique(array_filter(array_map('intval', (array) $days), fn (int $d) => $d > 0)));
        rsort($days);

        return $days;
    }

    public function prorationPolicy(): ProrationPolicy
    {
        return ProrationPolicy::tryFrom((string) ($this->row()->proration_policy ?? config('legalworkspace.subscriptions.proration_policy', 'none')))
            ?? ProrationPolicy::None;
    }

    /** @return array<string, mixed> */
    public function subscriptionPayload(): array
    {
        $row = $this->row();

        return [
            'free_launch_enabled' => $this->freeLaunchEnabled(),
            'free_launch_active' => $this->freeLaunchActive(),
            'free_launch_entitlements' => $this->freeLaunchEntitlementsSaved(),
            'plans_visible' => $this->plansVisible(),
            'purchases_enabled' => $this->purchasesEnabled(),
            'paid_mode_starts_at' => $this->paidModeStartsAt()?->toIso8601String(),
            'paid_mode_notice_days' => $this->paidModeNoticeDays(),
            'free_launch_ended_at' => $row->free_launch_ended_at?->toIso8601String(),
            'proration_policy' => $this->prorationPolicy()->value,
            'enforcement_enabled' => $this->enforcement(),
            'trial_enabled' => $this->trialEnabled(),
            'trial_days' => $this->trialDays(),
            'grace_days' => $this->graceDays(),
            'timezone' => $this->timezone(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $row = $this->row();

        return [
            'saved' => $row->exists,
            'enforcement_enabled' => $this->enforcement(),
            'trial_enabled' => (bool) ($row->trial_enabled ?? config('legalworkspace.subscriptions.trial.enabled')),
            'trial_days' => $this->trialDays(),
            'grace_days' => $this->graceDays(),
            'reminder_days' => $this->reminderDays(),
            'currency' => $this->currency(),
            'timezone' => $this->timezone(),
            'tax_percent' => $this->taxPercent(),
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    // ── Phase 17 group B: invoices, tax, reminders, webhooks (docs/BILLING_AND_INVOICES.md, docs/PAYMENT_ARCHITECTURE.md) ──

    public function invoicePrefix(): string
    {
        $prefix = (string) ($this->row()->invoice_prefix ?: config('legalworkspace.subscriptions.invoice.prefix', 'INV'));

        return $prefix !== '' ? $prefix : 'INV';
    }

    /**
     * Seller details printed on invoices: the saved business settings ?? `.env` (`BILLING_SELLER_*`); the name falls back
     * to the company name of the branding settings. Nothing is hardcoded.
     *
     * @return array{name: string, address: ?string, state: ?string, gstin: ?string}
     */
    public function seller(): array
    {
        $row = $this->row();
        $config = (array) config('legalworkspace.subscriptions.invoice');

        return [
            'name' => (string) ($row->seller_name ?: (($config['seller_name'] ?? null) ?: config('legalworkspace.branding.company_name'))),
            'address' => ($row->seller_address ?: ($config['seller_address'] ?? null)) ?: null,
            'state' => ($row->seller_state ?: ($config['seller_state'] ?? null)) ?: null,
            'gstin' => ($row->seller_gstin ?: ($config['seller_tax_id'] ?? null)) ?: null,
        ];
    }

    public function taxLabel(): string
    {
        $label = (string) ($this->row()->tax_label ?: config('legalworkspace.subscriptions.invoice.tax_label', 'Tax'));

        return $label !== '' ? $label : 'Tax';
    }

    /**
     * Whether invoices may be issued as tax invoices. Off until the owner has verified the tax configuration (D12): while
     * off the PDF says "Invoice / payment receipt" and "Not a GST tax invoice".
     */
    public function taxInvoiceReady(): bool
    {
        return (bool) ($this->row()->tax_invoice_ready ?? config('legalworkspace.subscriptions.invoice.tax_invoice_ready', false));
    }

    /** @return array<int, int> days after expiry on which a reminder is sent (D11), smallest first */
    public function afterExpiryDays(): array
    {
        $days = $this->row()->after_expiry_days ?? config('legalworkspace.subscriptions.after_expiry_days', [1, 7]);
        $days = array_values(array_unique(array_filter(array_map('intval', (array) $days), fn (int $d) => $d > 0 && $d <= 365)));
        sort($days);

        return $days;
    }

    /**
     * Channels used for renewal reminders besides in-app (always on). Still filtered by the advocate's notification
     * preferences and the channel drivers (log / test in development).
     *
     * @return array<int, string>
     */
    public function reminderChannels(): array
    {
        $allowed = ['push', 'email', 'sms', 'whatsapp'];
        $saved = $this->row()->reminder_channels ?? config('legalworkspace.subscriptions.reminder_channels', $allowed);

        return array_values(array_intersect($allowed, array_map('strval', (array) $saved)));
    }

    /** Verified webhook events older than this are refused (replay protection). */
    public function webhookReplayWindowSeconds(): int
    {
        return max(60, (int) config('legalworkspace.subscriptions.webhook_replay_window_minutes', 1440) * 60);
    }

    /** @return array<string, mixed> */
    public function invoicePayload(): array
    {
        return [
            'seller' => $this->seller(),
            'tax_label' => $this->taxLabel(),
            'tax_percent' => $this->taxPercent(),
            'invoice_prefix' => $this->invoicePrefix(),
            'tax_invoice_ready' => $this->taxInvoiceReady(),
            'currency' => $this->currency(),
            'updated_at' => $this->row()->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function reminderPayload(): array
    {
        return [
            'reminder_days' => $this->reminderDays(),
            'after_expiry_days' => $this->afterExpiryDays(),
            'reminder_channels' => ['in_app', ...$this->reminderChannels()],
            'enforcement_enabled' => $this->enforcement(),
            'updated_at' => $this->row()->updated_at?->toIso8601String(),
        ];
    }
}

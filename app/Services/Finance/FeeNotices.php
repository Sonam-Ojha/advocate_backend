<?php

namespace App\Services\Finance;

use App\Enums\FeePaymentStatus;
use App\Enums\FeeStatus;
use App\Enums\FinanceAuditType;
use App\Enums\NotificationCategory;
use App\Models\ClientFee;
use App\Models\ClientPayment;
use App\Models\User;
use App\Services\Billing\Money;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Carbon\CarbonImmutable;

/**
 * Fee messages (Phase 13) through the Notifier, category `fee_updates`.
 *
 * To the client: invoice issued, payment received, reminders before the due
 * date and after it. A client is reached only through their client portal
 * account (in-app, push, email by their own choices); a client without one
 * gets nothing until an SMS / WhatsApp provider exists, and the caller is
 * told so. To the advocate: one notice when a fee becomes overdue.
 * Every message has a stable event key: it is sent once.
 */
class FeeNotices
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly Money $money,
        private readonly FinanceSettings $settings,
        private readonly FinanceAuditLog $audit,
    ) {}

    public function invoiceIssued(ClientFee $fee): void
    {
        $this->toClient($fee, 'fees.invoice_issued', "fee:{$fee->id}:issued");
    }

    public function paymentReceived(ClientPayment $payment): void
    {
        $user = $this->portalUser($payment->client?->user);
        if ($user === null) {
            return;
        }
        $this->notifier->send($user, new NotificationMessage(NotificationCategory::FeeUpdates, 'fees.payment_received', [
            'receipt' => $payment->receipt_number,
            'amount' => $this->money->format($payment->amount_minor, $payment->currency),
            'practice' => $this->practiceName($payment->organization),
        ], "payment:{$payment->id}:received", ['type' => 'payment', 'payment' => $payment->uuid], $payment->organization_id));
    }

    /** The advocate's "Send reminder" button: once a day per fee. Returns whether the client could be reached. */
    public function remindNow(PracticeContext $context, ClientFee $fee, string $today): bool
    {
        if ($fee->paymentStatus($today) === null || $fee->paymentStatus($today) === FeePaymentStatus::Paid) {
            ApiAbort::with(__('finance.errors.nothing_due'), 'nothing_due', 409);
        }
        if ($this->portalUser($fee->client?->user) === null) {
            ApiAbort::with(__('finance.errors.client_no_portal'), 'client_no_portal', 409);
        }
        $kind = $fee->paymentStatus($today) === FeePaymentStatus::Overdue ? 'fees.reminder_overdue' : 'fees.reminder_due';
        $sent = $this->toClient($fee, $kind, "fee:{$fee->id}:manual:{$today}");
        if (! $sent) {
            ApiAbort::with(__('finance.errors.reminder_already_sent'), 'reminder_already_sent', 409);
        }
        $fee->forceFill(['last_reminded_at' => now()])->save();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::ReminderSent, 'fee', $fee->uuid, ['number' => $fee->number, 'manual' => true]);

        return true;
    }

    /**
     * Scheduled reminders for every practice (legalworkspace:send-fee-reminders, daily).
     *
     * @return array{due: int, overdue: int, advocate: int}
     */
    public function run(): array
    {
        $sent = ['due' => 0, 'overdue' => 0, 'advocate' => 0];
        ClientFee::query()->with(['client.user', 'organization', 'advocate'])
            ->where('status', FeeStatus::Issued->value)->whereNotNull('due_date')
            ->whereColumn('paid_minor', '<', 'total_minor')
            ->chunkById(200, function ($fees) use (&$sent) {
                foreach ($fees as $fee) {
                    $settings = $this->settings->for($fee->organization);
                    $timezone = $fee->organization->timezone ?: (string) config('legalworkspace.practice.default_timezone');
                    $today = CarbonImmutable::now($timezone)->startOfDay();
                    $days = (int) $today->diffInDays(CarbonImmutable::parse($fee->due_date->toDateString(), $timezone), false);

                    if ($days < 0 && $this->toAdvocate($fee)) {
                        $sent['advocate']++;
                    }
                    if (! $settings->reminders_enabled) {
                        continue;
                    }
                    $every = (int) $settings->overdue_reminder_every;
                    $kind = match (true) {
                        $days >= 0 && in_array($days, array_map('intval', (array) $settings->reminder_days), true) => 'due',
                        $days < 0 && $every > 0 && (-$days === 1 || -$days % $every === 0) => 'overdue',
                        default => null,
                    };
                    if ($kind !== null && $this->toClient($fee, "fees.reminder_{$kind}", "fee:{$fee->id}:{$kind}:".$today->toDateString())) {
                        $sent[$kind]++;
                        $fee->forceFill(['last_reminded_at' => now()])->save();
                        $this->audit->record($fee->organization, null, FinanceAuditType::ReminderSent, 'fee', $fee->uuid, ['number' => $fee->number, 'kind' => $kind]);
                    }
                }
            });

        return $sent;
    }

    /** Whether the client has a portal account that can be told about fees. */
    public function reachable(ClientFee $fee): bool
    {
        return $this->portalUser($fee->client?->user) !== null;
    }

    private function toClient(ClientFee $fee, string $kind, string $eventKey): bool
    {
        $user = $this->portalUser($fee->client?->user);
        if ($user === null) {
            return false;
        }

        return $this->notifier->send($user, new NotificationMessage(NotificationCategory::FeeUpdates, $kind, [
            'number' => (string) $fee->number,
            'title' => $fee->title,
            'amount' => $this->money->format($fee->balanceMinor(), $fee->currency),
            'due_date' => $fee->due_date?->format('d M Y') ?? '',
            'practice' => $this->practiceName($fee->organization),
        ], $eventKey, ['type' => 'fee', 'fee' => $fee->uuid], $fee->organization_id)) !== [];
    }

    private function toAdvocate(ClientFee $fee): bool
    {
        $advocate = $fee->advocate ?? $fee->organization->owner;
        if ($advocate === null) {
            return false;
        }

        return $this->notifier->send($advocate, new NotificationMessage(NotificationCategory::FeeUpdates, 'fees.overdue_advocate', [
            'number' => (string) $fee->number,
            'client' => (string) $fee->client?->name,
            'amount' => $this->money->format($fee->balanceMinor(), $fee->currency),
            'due_date' => $fee->due_date?->format('d M Y') ?? '',
        ], "fee:{$fee->id}:overdue", ['type' => 'fee', 'fee' => $fee->uuid], $fee->organization_id)) !== [];
    }

    private function portalUser(?User $user): ?User
    {
        return $user !== null && $user->isActive() ? $user : null;
    }

    private function practiceName($organization): string
    {
        return (string) ($this->settings->for($organization)->business_name ?: $organization->name);
    }
}

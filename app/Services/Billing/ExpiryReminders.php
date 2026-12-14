<?php

namespace App\Services\Billing;

use App\Enums\AccessStatus;
use App\Enums\NotificationChannel;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * Subscription expiry messages (Phase 11; Phase 17 D11), run by the scheduler:
 *
 *  - a reminder on each configured day before expiry (`reminder_days`, 30, 15, 7, 3, 1 and 0 = the expiry date by
 *    default), for trials and paid periods;
 *  - one notice when the grace period starts and one when the account becomes read-only (or the trial ends);
 *  - Phase 17: a reminder on each configured day after a paid period ended (`after_expiry_days`, 1 and 7 by default).
 *
 * Channels: in-app always, plus the channels the Super Admin chose (`reminder_channels`), still filtered by each
 * advocate's preferences and the channel drivers (log / test until providers are approved). Nothing is sent while
 * enforcement is off, during free launch, to an advocate with complimentary access (lifetime or temporary), for a
 * cancelled renewal, or to a suspended / refunded subscription. Each message has a stable event key, so running the
 * command again (or on two servers) never sends it twice (Notifier). Hearing reminders are a different job and keep
 * running for every advocate, whatever their subscription.
 */
class ExpiryReminders
{
    /** How long after the change a missed "grace started" / "read-only" notice is still sent. */
    private const CATCH_UP_DAYS = 7;

    public function __construct(
        private readonly BillingSettings $settings,
        private readonly SubscriptionAccess $access,
        private readonly BillingNotices $notices,
        private readonly PaymentAttempts $attempts,
    ) {}

    /** @return array{reminders: int, notices: int} */
    public function run(): array
    {
        $sent = ['reminders' => 0, 'notices' => 0];
        if (! $this->settings->enforcement() || $this->settings->freeLaunchActive()) {
            return $sent;
        }

        $now = CarbonImmutable::now();
        $reminderDays = $this->settings->reminderDays();
        $afterDays = $this->settings->afterExpiryDays();
        $channels = [NotificationChannel::InApp, ...array_map(fn (string $c) => NotificationChannel::from($c), $this->settings->reminderChannels())];
        $from = $now->subDays(max($this->settings->graceDays() + self::CATCH_UP_DAYS, max([0, ...$afterDays]) + 1));
        $to = $now->addDays(max([1, ...$reminderDays]) + 1);

        Subscription::query()->with(['user', 'plan'])
            ->whereBetween('ends_at', [$from, $to])
            ->whereNotIn('status', [SubscriptionStatus::Suspended->value, SubscriptionStatus::Refunded->value, SubscriptionStatus::Cancelled->value])
            ->orderBy('id')
            ->chunkById(200, function ($subscriptions) use (&$sent, $reminderDays, $afterDays, $channels) {
                foreach ($subscriptions as $subscription) {
                    $user = $subscription->user;
                    $state = $user !== null && $user->isActive() ? $this->access->for($user, false) : null;
                    // Phase 17: a cancelled renewal gets no renewal reminders (free launch and suspension match nothing below).
                    if ($state === null || $state->isComplimentary() || $state->subscription === null || $subscription->cancel_at_period_end) {
                        continue;
                    }

                    $key = "subscription:{$subscription->id}:{$subscription->ends_at->timestamp}";
                    $date = $this->settings->displayDate($subscription->ends_at);
                    $send = function (string $counter, string $kind, array $params, string $eventKey) use (&$sent, $user, $channels) {
                        if ($this->notices->send($user, $kind, $params, $eventKey, $channels) > 0) {
                            $sent[$counter]++;
                        }
                    };

                    match ($state->status) {
                        AccessStatus::Trial, AccessStatus::Active => in_array($state->daysLeft, $reminderDays, true)
                            ? $send('reminders', match (true) {
                                $state->daysLeft === 0 => 'expires_today',
                                $state->status === AccessStatus::Trial => 'trial_expiring',
                                default => 'expiring',
                            }, ['days' => (string) $state->daysLeft, 'date' => $date], "{$key}:expiring:{$state->daysLeft}")
                            : null,
                        AccessStatus::Grace => $send('notices', 'grace_started',
                            ['date' => $this->settings->displayDate($state->graceEndsAt)], "{$key}:grace"),
                        AccessStatus::Expired => $send('notices',
                            $state->graceEndsAt === null ? 'trial_ended' : 'read_only', ['date' => $date], "{$key}:read-only"),
                        default => null,
                    };

                    // After a paid period ended (not a trial): reminders on the configured days.
                    $since = -$this->settings->daysUntil($subscription->ends_at);
                    if (in_array($state->status, [AccessStatus::Grace, AccessStatus::Expired], true) && $state->graceEndsAt !== null
                        && in_array($since, $afterDays, true)) {
                        $send('reminders', 'expired_reminder', ['days' => (string) $since, 'date' => $date], "{$key}:after:{$since}");
                    }
                }
            });

        return $sent;
    }

    /** Payments that were started but never finished are closed after a day, so history is not left "in progress". */
    public function closeAbandonedPayments(): int
    {
        return $this->attempts->closeAbandoned();
    }
}

<?php

namespace App\Services\Billing;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/**
 * Subscription notifications (category `subscription`) through the Phase 07
 * Notifier: channel preferences, delivery history and duplicate protection
 * apply. Kinds: lang notifications.php → subscription.*; params hold plain
 * values (plan name, dates, amounts), never translated text.
 */
class BillingNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param  array<string, string>  $params
     * @param  array<int, NotificationChannel>|null  $onlyChannels  Phase 17 D11: the reminder channels chosen by the admin
     * @return int deliveries made now (0 = already sent earlier, or the account is not active)
     */
    public function send(User $user, string $kind, array $params, string $eventKey, ?array $onlyChannels = null): int
    {
        if (! $user->isActive()) {
            return 0;
        }

        return count($this->notifier->send($user, new NotificationMessage(
            NotificationCategory::Subscription,
            "subscription.{$kind}",
            $params,
            $eventKey,
            ['type' => 'subscription'],
            onlyChannels: $onlyChannels,
        )));
    }
}

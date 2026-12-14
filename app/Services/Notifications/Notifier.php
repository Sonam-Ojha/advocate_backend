<?php

namespace App\Services\Notifications;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationChannel;
use App\Models\NotificationDelivery;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one message to one user on every channel they get for its category
 * and records each attempt in notification_deliveries (delivery history).
 *
 * Duplicate protection: the delivery row is written first with a unique key
 * (event + recipient + channel); if it already exists the channel is
 * skipped, so a retried job or a second worker never sends twice.
 */
class Notifier
{
    public function __construct(
        private readonly NotificationPreferences $preferences,
        private readonly ChannelDrivers $channels,
    ) {}

    /** @return array<int, NotificationDelivery> deliveries attempted now */
    public function send(User $user, NotificationMessage $message): array
    {
        $locale = $user->preferredLocale() ?: (string) config('app.locale');
        $deliveries = [];

        $channels = $message->ignorePreferences
            ? array_values(array_filter(NotificationChannel::cases(), fn (NotificationChannel $c) => $this->channels->enabled($c)))
            : $this->preferences->channelsFor($user, $message->category);
        foreach ($channels as $channel) {
            if ($message->onlyChannels !== null && ! in_array($channel, $message->onlyChannels, true)) {
                continue;
            }
            try {
                $delivery = NotificationDelivery::query()->create([
                    'user_id' => $user->id,
                    'organization_id' => $message->organizationId,
                    'hearing_reminder_id' => $message->reminderId,
                    'notification_campaign_id' => $message->campaignId,
                    'category' => $message->category,
                    'kind' => $message->kind,
                    'params' => $message->params,
                    'channel' => $channel,
                    'provider' => $channel->value === 'in_app' ? 'database' : $this->channels->providerName($channel),
                    'status' => DeliveryStatus::Pending,
                    'dedupe_key' => mb_substr("{$message->eventKey}:u{$user->id}:{$channel->value}", 0, 160),
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // already sent (or being sent) on this channel
            }

            $driver = $this->channels->driver($channel);
            if ($driver === null) {
                $result = ChannelResult::failed('unknown_provider');
            } else {
                try {
                    $result = $driver->send($user, $message, $locale);
                    $delivery->provider = $driver->provider();
                } catch (Throwable $e) {
                    Log::warning('Notification channel failed.', ['channel' => $channel->value, 'kind' => $message->kind, 'error' => class_basename($e)]);
                    $result = ChannelResult::failed('exception_'.class_basename($e));
                }
            }

            $now = Carbon::now();
            $delivery->fill([
                'status' => $result->status,
                'error_code' => $result->errorCode,
                'provider_message_id' => $result->providerMessageId,
                'sent_at' => $result->status->reached() ? $now : null,
                'failed_at' => $result->status === DeliveryStatus::Failed ? $now : null,
            ])->save();

            $deliveries[] = $delivery;
        }

        return $deliveries;
    }
}

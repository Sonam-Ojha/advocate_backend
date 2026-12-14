<?php

namespace App\Services\Notifications;

use App\Enums\NotificationChannel;
use App\Services\Notifications\Channels\ExpoPushChannel;
use App\Services\Notifications\Channels\InAppChannel;
use App\Services\Notifications\Channels\LogChannel;
use App\Services\Notifications\Channels\MailChannel;

/**
 * Picks the driver for each channel from config('legalworkspace.notifications.channels').
 * Adding a provider (an SMS gateway, WhatsApp Business, FCM) = a ChannelDriver
 * class added here + its keys in .env; nothing else changes.
 */
class ChannelDrivers
{
    /** @var array<string, array<string, class-string<ChannelDriver>>> channel => provider => driver */
    public const DRIVERS = [
        'push' => ['log' => LogChannel::class, 'expo' => ExpoPushChannel::class],
        'sms' => ['log' => LogChannel::class],
        'whatsapp' => ['log' => LogChannel::class],
    ];

    /** Whether this deployment delivers on the channel at all. */
    public function enabled(NotificationChannel $channel): bool
    {
        return $channel === NotificationChannel::InApp
            || (bool) config("legalworkspace.notifications.channels.{$channel->configKey()}.enabled", false);
    }

    /** Null when the configured provider is unknown (the delivery is then recorded as failed). */
    public function driver(NotificationChannel $channel): ?ChannelDriver
    {
        return match ($channel) {
            NotificationChannel::InApp => app(InAppChannel::class),
            NotificationChannel::Email => app(MailChannel::class),
            default => $this->provider($channel),
        };
    }

    public function providerName(NotificationChannel $channel): string
    {
        $name = (string) config("legalworkspace.notifications.channels.{$channel->configKey()}.provider", '');

        return $name !== '' ? $name : 'log';
    }

    private function provider(NotificationChannel $channel): ?ChannelDriver
    {
        $class = self::DRIVERS[$channel->value][$this->providerName($channel)] ?? null;
        if ($class === null) {
            return null;
        }

        return $class === LogChannel::class ? new LogChannel($channel) : app($class);
    }
}

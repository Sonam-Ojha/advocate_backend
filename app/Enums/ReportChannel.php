<?php

namespace App\Enums;

/**
 * Delivery of a finished report (Phase 17, D18): always in-app (the console's report history); `email` adds an email through
 * the Notifier's email driver (log / test mode until a provider is configured).
 */
enum ReportChannel: string
{
    case InApp = 'in_app';
    case Email = 'email';

    /** @return list<NotificationChannel> */
    public function notificationChannels(): array
    {
        return $this === self::Email ? [NotificationChannel::InApp, NotificationChannel::Email] : [NotificationChannel::InApp];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

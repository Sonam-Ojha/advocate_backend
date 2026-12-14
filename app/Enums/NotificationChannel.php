<?php

namespace App\Enums;

/**
 * Delivery channels. In-app (the database notification list) is always on;
 * the others are switched on per deployment in config('legalworkspace.notifications.channels')
 * and per user in their notification preferences.
 */
enum NotificationChannel: string
{
    case InApp = 'in_app';
    case Push = 'push';
    case Email = 'email';
    case Sms = 'sms';
    case WhatsApp = 'whatsapp';

    /** Key in config('legalworkspace.notifications.channels'). */
    public function configKey(): string
    {
        return match ($this) {
            self::Email => 'mail',
            default => $this->value,
        };
    }

    /** In-app notifications cannot be switched off (they are the delivery history's anchor). */
    public function isLocked(): bool
    {
        return $this === self::InApp;
    }
}

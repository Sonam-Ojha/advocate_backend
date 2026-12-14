<?php

namespace App\Services\Notifications\Channels;

use App\Enums\DeliveryStatus;
use App\Models\User;
use App\Notifications\Account\SystemNotification;
use App\Services\Notifications\ChannelDriver;
use App\Services\Notifications\ChannelResult;
use App\Services\Notifications\NotificationLink;
use App\Services\Notifications\NotificationMessage;

/** The in-app notification list (database channel: `{kind, params}` plus routing hints from NotificationLink). */
class InAppChannel implements ChannelDriver
{
    public function provider(): string
    {
        return 'database';
    }

    public function send(User $user, NotificationMessage $message, string $locale): ChannelResult
    {
        $user->notifyNow(new SystemNotification($message->kind, $message->params, NotificationLink::from($message->data)));

        return new ChannelResult(DeliveryStatus::Sent);
    }
}

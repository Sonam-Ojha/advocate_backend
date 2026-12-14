<?php

namespace App\Services\Notifications\Channels;

use App\Enums\DeliveryStatus;
use App\Models\User;
use App\Notifications\Account\MessageMail;
use App\Services\Notifications\ChannelDriver;
use App\Services\Notifications\ChannelResult;
use App\Services\Notifications\NotificationMessage;
use Illuminate\Support\Facades\Notification;

/**
 * Email through Laravel's mailer (MAIL_MAILER). With the "log" or "array"
 * mailer nothing leaves the machine and the delivery is recorded as logged.
 * Production SMTP settings are pending (KNOWN_ISSUES).
 */
class MailChannel implements ChannelDriver
{
    public function provider(): string
    {
        return (string) config('mail.default');
    }

    public function send(User $user, NotificationMessage $message, string $locale): ChannelResult
    {
        if (! $user->email) {
            return ChannelResult::skipped('no_email');
        }

        Notification::sendNow($user, new MessageMail($message->title($locale), $message->body($locale)), ['mail']);

        return new ChannelResult(in_array($this->provider(), ['log', 'array'], true) ? DeliveryStatus::Logged : DeliveryStatus::Sent);
    }
}

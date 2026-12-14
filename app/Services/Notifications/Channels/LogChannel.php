<?php

namespace App\Services\Notifications\Channels;

use App\Enums\DeliveryStatus;
use App\Enums\NotificationChannel;
use App\Models\User;
use App\Services\Notifications\ChannelDriver;
use App\Services\Notifications\ChannelResult;
use App\Services\Notifications\NotificationMessage;
use Illuminate\Support\Facades\Log;

/**
 * Development adapter for push, SMS and WhatsApp until real providers are
 * chosen: sends nothing and writes only the channel, the kind and the last
 * four digits of the number (never the text or token). Refuses to pretend
 * in production: a deployment that enables a channel must configure a provider.
 */
class LogChannel implements ChannelDriver
{
    public function __construct(private readonly NotificationChannel $channel) {}

    public function provider(): string
    {
        return 'log';
    }

    public function send(User $user, NotificationMessage $message, string $locale): ChannelResult
    {
        if (app()->isProduction()) {
            return ChannelResult::failed('log_driver_in_production');
        }

        $context = ['channel' => $this->channel->value, 'kind' => $message->kind, 'locale' => $locale];
        if ($this->channel === NotificationChannel::Push) {
            $tokens = $user->pushTokens()->count();
            if ($tokens === 0) {
                return ChannelResult::skipped('no_push_token');
            }
            $context['devices'] = $tokens;
        } else {
            if (! $user->phone) {
                return ChannelResult::skipped('no_phone');
            }
            $context['phone'] = '••••'.substr((string) $user->phone, -4);
        }

        Log::info('[Notification test adapter] Message not sent.', $context);

        return new ChannelResult(DeliveryStatus::Logged);
    }
}

<?php

namespace App\Services\Notifications;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Enums\PlatformRole;
use App\Models\NotificationPreference;
use App\Models\User;

/**
 * Per-user channel choices per category. In-app is always on; a channel the
 * deployment has not enabled is shown as unavailable and never used.
 * Without a saved choice the user gets config('legalworkspace.notifications.defaults').
 */
class NotificationPreferences
{
    public function __construct(private readonly ChannelDrivers $channels) {}

    /** @return array<int, NotificationChannel> channels to use for this user and category */
    public function channelsFor(User $user, NotificationCategory $category): array
    {
        $saved = $this->saved($user);

        return array_values(array_filter(NotificationChannel::cases(), fn (NotificationChannel $channel) => $this->channels->enabled($channel)
            && ($channel->isLocked() || ($saved[$category->value][$channel->value] ?? $this->default($channel)))));
    }

    /**
     * @return array{categories: array<int, array<string, mixed>>}
     */
    public function payload(User $user): array
    {
        $saved = $this->saved($user);

        return [
            'categories' => array_map(fn (NotificationCategory $category) => [
                'key' => $category->value,
                'channels' => array_map(fn (NotificationChannel $channel) => [
                    'channel' => $channel->value,
                    'enabled' => $channel->isLocked() || ($saved[$category->value][$channel->value] ?? $this->default($channel)),
                    'available' => $this->channels->enabled($channel),
                    'locked' => $channel->isLocked(),
                ], NotificationChannel::cases()),
            ], $this->categories($user)),
        ];
    }

    /**
     * @param  array<string, array<string, bool>>  $choices  category => channel => enabled
     */
    public function update(User $user, array $choices): void
    {
        $allowed = array_map(fn (NotificationCategory $c) => $c->value, $this->categories($user));
        foreach ($choices as $category => $channels) {
            if (! in_array($category, $allowed, true)) {
                continue;
            }
            foreach ($channels as $channel => $enabled) {
                $channelEnum = NotificationChannel::tryFrom($channel);
                if ($channelEnum === null || $channelEnum->isLocked()) {
                    continue;
                }
                NotificationPreference::query()->updateOrCreate(
                    ['user_id' => $user->id, 'category' => $category, 'channel' => $channel],
                    ['enabled' => (bool) $enabled],
                );
            }
        }
    }

    /** @return array<int, NotificationCategory> */
    public function categories(User $user): array
    {
        return NotificationCategory::forRole($user->hasRole(PlatformRole::Advocate->value));
    }

    private function default(NotificationChannel $channel): bool
    {
        return (bool) config("legalworkspace.notifications.defaults.{$channel->value}", false);
    }

    /** @return array<string, array<string, bool>> */
    private function saved(User $user): array
    {
        $saved = [];
        foreach ($user->notificationPreferences()->get() as $preference) {
            $saved[$preference->category->value][$preference->channel->value] = $preference->enabled;
        }

        return $saved;
    }
}

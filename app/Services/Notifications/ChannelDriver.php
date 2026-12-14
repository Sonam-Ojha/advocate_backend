<?php

namespace App\Services\Notifications;

use App\Models\User;

/**
 * One delivery provider for one channel. Drivers render the message in the
 * recipient's language, never log its text, phone number, email address or
 * push token, and report the outcome instead of throwing for expected
 * failures (no address, provider refused). A new provider is a new class
 * registered in ChannelDrivers::DRIVERS and chosen with NOTIFY_*_PROVIDER.
 */
interface ChannelDriver
{
    /** Provider name stored with each delivery, e.g. "log", "expo", "smtp". */
    public function provider(): string;

    public function send(User $user, NotificationMessage $message, string $locale): ChannelResult;
}

<?php

namespace App\Notifications\Account;

/** Security notice when the mobile app signs in on a device (a new token). */
class NewDeviceSignInNotification extends AccountNotification
{
    public function __construct(private readonly string $device) {}

    public function kind(): string
    {
        return 'account.new_device';
    }

    public function params(): array
    {
        return ['device' => $this->device];
    }
}

<?php

namespace App\Notifications\Account;

use App\Enums\PlatformRole;

/** Sent once, when an advocate or client registers. */
class WelcomeNotification extends AccountNotification
{
    public function __construct(private readonly PlatformRole $role) {}

    public function kind(): string
    {
        return $this->role === PlatformRole::Advocate ? 'account.welcome_advocate' : 'account.welcome_client';
    }
}

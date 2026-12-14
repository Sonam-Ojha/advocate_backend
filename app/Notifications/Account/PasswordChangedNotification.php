<?php

namespace App\Notifications\Account;

/** Security notice after a password is set, changed or reset. */
class PasswordChangedNotification extends AccountNotification
{
    public function __construct(private readonly bool $viaReset = false) {}

    public function kind(): string
    {
        return $this->viaReset ? 'account.password_reset' : 'account.password_changed';
    }
}

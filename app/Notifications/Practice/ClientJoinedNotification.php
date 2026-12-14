<?php

namespace App\Notifications\Practice;

use App\Notifications\Account\AccountNotification;

/** Tells the inviting advocate that a client accepted the portal invitation. */
class ClientJoinedNotification extends AccountNotification
{
    public function __construct(private readonly string $clientName) {}

    public function kind(): string
    {
        return 'practice.client_joined';
    }

    public function params(): array
    {
        return ['client' => $this->clientName];
    }
}

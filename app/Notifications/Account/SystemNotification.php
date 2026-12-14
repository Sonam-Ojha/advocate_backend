<?php

namespace App\Notifications\Account;

/**
 * In-app notification sent through App\Services\Notifications\Notifier
 * (Phase 07: hearing reminders and hearing updates). Stores only `{kind, params}` and, since
 * Phase 14, routing hints (`type` + uuids, see NotificationLink) so a tap can open the item.
 */
class SystemNotification extends AccountNotification
{
    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $link
     */
    public function __construct(private readonly string $kind, private readonly array $params, private readonly array $link = []) {}

    /**
     * @return array<string, string>
     */
    public function link(): array
    {
        return $this->link;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    /**
     * @return array<string, string>
     */
    public function params(): array
    {
        return $this->params;
    }
}

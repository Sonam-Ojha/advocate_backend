<?php

namespace App\Notifications\Account;

use Illuminate\Notifications\Notification;

/**
 * Base class for in-app account notifications (database channel only).
 *
 * The stored payload is `{kind, params}`; NotificationResource turns it into
 * a title and body in the reader's language (lang/{locale}/notifications.php).
 * Email, push, SMS and WhatsApp delivery are a later phase.
 */
abstract class AccountNotification extends Notification
{
    /** Key in lang/{locale}/notifications.php, e.g. "account.welcome". */
    abstract public function kind(): string;

    /**
     * Replacement parameters for the translated title and body.
     *
     * @return array<string, string>
     */
    public function params(): array
    {
        return [];
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Where a tap leads: routing hints only (a `type` and uuids, never practice text). Empty = nowhere.
     *
     * @return array<string, string>
     */
    public function link(): array
    {
        return [];
    }

    /**
     * @return array{kind: string, params: array<string, string>, link?: array<string, string>}
     */
    public function toArray(object $notifiable): array
    {
        $link = $this->link();

        return ['kind' => $this->kind(), 'params' => $this->params()] + ($link === [] ? [] : ['link' => $link]);
    }
}

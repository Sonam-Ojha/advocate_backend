<?php

namespace App\Services\Admin;

use App\Enums\AdminStatus;
use App\Enums\NotificationCategory;
use App\Models\AdminInvitation;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/**
 * Messages from the platform team to a user (Phase 16): category `account_updates`, through the Notifier (the reader's
 * channel choices, one message per event key). Titles and bodies are `notifications.<kind>` in lang/en and lang/hi; params
 * carry names and labels only, never internal notes, reasons written for admins, or practice data.
 */
class AdminNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    public function invited(User $to, AdminInvitation $invitation, User $by): void
    {
        $this->send($to, 'admin.invited', ['name' => $by->name], "admin:invitation:{$invitation->id}:sent",
            ['type' => 'admin_invitation', 'invitation' => (string) $invitation->uuid]);
    }

    public function invitationAnswered(User $to, AdminInvitation $invitation, User $by, bool $accepted): void
    {
        $event = $accepted ? 'accepted' : 'rejected';
        $this->send($to, "admin.invitation_{$event}", ['name' => $by->name], "admin:invitation:{$invitation->id}:{$event}", []);
    }

    public function adminAccessChanged(User $to, AdminStatus $status): void
    {
        $this->send($to, "admin.access_{$status->value}", [], "admin:access:{$to->id}:{$status->value}:".now()->getTimestamp(), []);
    }

    /**
     * Shared entry for the Phase 16 modules (verification, support, feedback, account status, complimentary access).
     *
     * @param  array<string, string>  $params
     * @param  array<string, string>  $link
     */
    public function send(User $to, string $kind, array $params, string $eventKey, array $link = []): void
    {
        $this->notifier->send($to, new NotificationMessage(NotificationCategory::AccountUpdates, $kind, $params, $eventKey, $link));
    }
}

<?php

namespace App\Services\Chambers;

use App\Enums\NotificationCategory;
use App\Models\Organization;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/**
 * Chamber notifications (category chamber_updates) through the Phase 07
 * Notifier: preferences, delivery history and duplicate protection apply.
 * Kinds: lang notifications.php → chambers.*; params never hold role keys or
 * translated text.
 */
class ChamberNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $data  deep-link data for push (chamber / case / hearing / task uuid)
     */
    public function send(?User $user, Organization $organization, string $kind, array $params, string $eventKey, array $data = []): void
    {
        if ($user === null || ! $user->isActive()) {
            return;
        }

        $this->notifier->send($user, new NotificationMessage(
            NotificationCategory::ChamberUpdates,
            "chambers.{$kind}",
            ['chamber' => $organization->name, ...$params],
            $eventKey,
            ['type' => 'chamber', 'chamber' => $organization->uuid, ...$data],
            $organization->id,
        ));
    }
}

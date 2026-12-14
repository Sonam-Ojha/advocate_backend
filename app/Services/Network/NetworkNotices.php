<?php

namespace App\Services\Network;

use App\Enums\NotificationCategory;
use App\Models\AdvocateConnection;
use App\Models\CaseReferral;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/**
 * Messages between advocates about connections and referrals (Phase 13),
 * through the Notifier: category `network_updates`, the reader's own channel
 * choices, one message per event (stable event keys). A message names the
 * other advocate and the referral's title only, never its description.
 */
class NetworkNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    public function connectionRequested(AdvocateConnection $connection, User $from, User $to): void
    {
        $this->send($to, 'network.connection_request', ['name' => $from->name],
            "network:conn:{$connection->id}:request:".$connection->requested_at?->getTimestamp(),
            ['type' => 'connection', 'advocate' => $from->uuid]);
    }

    public function connectionAccepted(AdvocateConnection $connection, User $by, User $to): void
    {
        $this->send($to, 'network.connection_accepted', ['name' => $by->name],
            "network:conn:{$connection->id}:accepted:".$connection->responded_at?->getTimestamp(),
            ['type' => 'connection', 'advocate' => $by->uuid]);
    }

    /** $event: received | accepted | rejected | withdrawn | completed */
    public function referral(CaseReferral $referral, string $event, User $actor, User $to): void
    {
        $this->send($to, "network.referral_{$event}", [
            'name' => $actor->name,
            'title' => $referral->title,
            'reference' => $referral->reference,
        ], "network:referral:{$referral->id}:{$event}", ['type' => 'referral', 'referral' => $referral->uuid]);
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $data
     */
    private function send(User $to, string $kind, array $params, string $eventKey, array $data): void
    {
        $this->notifier->send($to, new NotificationMessage(NotificationCategory::NetworkUpdates, $kind, $params, $eventKey, $data));
    }
}

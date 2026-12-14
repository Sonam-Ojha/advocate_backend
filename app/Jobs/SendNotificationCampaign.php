<?php

namespace App\Jobs;

use App\Models\NotificationCampaign;
use App\Services\Platform\Campaigns\Campaigns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one notification campaign (Phase 18, D9). Safe to retry: Campaigns::deliver() ignores campaigns that are not sending and
 * the Notifier never sends a channel twice to the same person (event key `campaign:{uuid}`).
 */
class SendNotificationCampaign implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public readonly int $campaignId) {}

    public function handle(Campaigns $campaigns): void
    {
        $campaign = NotificationCampaign::query()->find($this->campaignId);
        if ($campaign !== null) {
            $campaigns->deliver($campaign);
        }
    }
}

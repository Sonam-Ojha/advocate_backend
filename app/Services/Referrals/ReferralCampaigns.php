<?php

namespace App\Services\Referrals;

use App\Models\ReferralCampaign;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use Illuminate\Support\Facades\DB;

/** Referral campaigns (Phase 17 D13): Super Admin creates and edits them (audited); they are never deleted (end them instead). */
class ReferralCampaigns
{
    public function __construct(private readonly AdminAudit $audit) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor): ReferralCampaign
    {
        return DB::transaction(function () use ($data, $actor) {
            $campaign = ReferralCampaign::query()->create([...$data, 'created_by' => $actor->id]);
            $this->audit->record('referrals.campaign_created', 'referrals', ['type' => 'referral_campaign', 'uuid' => $campaign->uuid],
                null, $this->snapshot($campaign), actor: $actor);

            return $campaign;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(ReferralCampaign $campaign, array $data, User $actor): ReferralCampaign
    {
        return DB::transaction(function () use ($campaign, $data, $actor) {
            $before = $this->snapshot($campaign);
            $campaign->fill($data)->save();
            $this->audit->record('referrals.campaign_updated', 'referrals', ['type' => 'referral_campaign', 'uuid' => $campaign->uuid],
                $before, $this->snapshot($campaign), actor: $actor);

            return $campaign;
        });
    }

    /** @return array<string, mixed> */
    private function snapshot(ReferralCampaign $c): array
    {
        return [
            'name' => $c->name,
            'starts_at' => $c->starts_at?->toIso8601String(),
            'ends_at' => $c->ends_at?->toIso8601String(),
            'max_rewarded_referrals' => $c->max_rewarded_referrals,
            'is_active' => $c->is_active,
        ];
    }
}

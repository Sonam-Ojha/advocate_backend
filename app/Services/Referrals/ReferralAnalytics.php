<?php

namespace App\Services\Referrals;

use App\Enums\PlatformReferralStatus;
use App\Enums\ReferralRewardStatus;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\ReferralReward;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Platform referral analytics for the Super Admin (Phase 17 D13): counts only, from real rows, days in the platform
 * timezone (`legalworkspace.analytics.timezone`). Referrers are shown by masked name.
 */
class ReferralAnalytics
{
    /**
     * @return array<string, mixed>
     */
    public function report(CarbonImmutable $fromDay, CarbonImmutable $toDay): array
    {
        $tz = (string) config('legalworkspace.analytics.timezone', 'UTC');
        $from = $fromDay->setTimezone($tz)->startOfDay()->utc();
        $to = $toDay->setTimezone($tz)->endOfDay()->utc();
        $done = [PlatformReferralStatus::Qualified->value, PlatformReferralStatus::Rewarded->value];
        $cohort = fn () => PlatformReferral::query()->whereBetween('registered_at', [$from, $to]);

        $registrations = $cohort()->count();
        $converted = $cohort()->whereIn('status', $done)->count();
        $byStatus = $cohort()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n);
        $rejections = $cohort()->where('status', PlatformReferralStatus::Rejected->value)
            ->selectRaw('rejection_reason, COUNT(*) as total')->groupBy('rejection_reason')->pluck('total', 'rejection_reason')->map(fn ($n) => (int) $n);

        $rewards = ReferralReward::query()->whereBetween('created_at', [$from, $to])
            ->selectRaw('type, status, COUNT(*) as total, SUM(value) as value')->groupBy('type', 'status')->get()
            ->map(fn ($r) => ['type' => $r->type->value, 'status' => $r->status->value, 'count' => (int) $r->total, 'value' => (int) $r->value])->values();

        return [
            'from' => $fromDay->toDateString(),
            'to' => $toDay->toDateString(),
            'timezone' => $tz,
            'totals' => [
                'registrations' => $registrations,
                'qualified' => PlatformReferral::query()->whereBetween('qualified_at', [$from, $to])->count(),
                'rewarded' => PlatformReferral::query()->whereBetween('rewarded_at', [$from, $to])->count(),
                'rejected' => PlatformReferral::query()->whereBetween('rejected_at', [$from, $to])->count(),
                'conversion_percent' => $registrations === 0 ? null : round($converted * 100 / $registrations, 1),
                'rewards_granted' => ReferralReward::query()->where('status', ReferralRewardStatus::Granted->value)->whereBetween('granted_at', [$from, $to])->count(),
            ],
            'cohort_status' => (object) $byStatus->all(),
            'rejection_reasons' => (object) $rejections->all(),
            'rewards' => $rewards,
            'top_referrers' => $this->topReferrers($from, $to, $done),
            'by_campaign' => $this->byCampaign($from, $to, $done),
            'by_day' => $this->byDay($from, $to, $fromDay, $toDay, $tz),
        ];
    }

    /**
     * @param  list<string>  $done
     * @return list<array<string, mixed>>
     */
    private function topReferrers(CarbonImmutable $from, CarbonImmutable $to, array $done): array
    {
        $rows = PlatformReferral::query()->whereBetween('registered_at', [$from, $to])
            ->selectRaw('referrer_id, COUNT(*) as registrations, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as converted', $done)
            ->groupBy('referrer_id')->orderByDesc('converted')->orderByDesc('registrations')->limit(10)->get();
        $users = User::query()->whereIn('id', $rows->pluck('referrer_id'))->get()->keyBy('id');

        return $rows->map(fn ($r) => [
            'user' => $users->has($r->referrer_id) ? ['uuid' => $users[$r->referrer_id]->uuid, 'name' => ReferralPayloads::maskName($users[$r->referrer_id]->name)] : null,
            'registrations' => (int) $r->registrations,
            'qualified' => (int) $r->converted,
        ])->values()->all();
    }

    /**
     * @param  list<string>  $done
     * @return list<array<string, mixed>>
     */
    private function byCampaign(CarbonImmutable $from, CarbonImmutable $to, array $done): array
    {
        $rows = PlatformReferral::query()->whereBetween('registered_at', [$from, $to])
            ->selectRaw('referral_campaign_id, COUNT(*) as registrations, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as converted, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as rewarded',
                [...$done, PlatformReferralStatus::Rewarded->value])
            ->groupBy('referral_campaign_id')->get();
        $campaigns = ReferralCampaign::query()->whereIn('id', $rows->pluck('referral_campaign_id')->filter())->get()->keyBy('id');

        return $rows->map(fn ($r) => [
            'campaign' => $r->referral_campaign_id !== null && $campaigns->has($r->referral_campaign_id)
                ? ['uuid' => $campaigns[$r->referral_campaign_id]->uuid, 'name' => $campaigns[$r->referral_campaign_id]->name] : null,
            'registrations' => (int) $r->registrations,
            'qualified' => (int) $r->converted,
            'rewarded' => (int) $r->rewarded,
        ])->values()->all();
    }

    /** @return list<array{date: string, registrations: int, qualified: int}> */
    private function byDay(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $fromDay, CarbonImmutable $toDay, string $tz): array
    {
        $days = [];
        for ($d = $fromDay->startOfDay(); $d->lte($toDay); $d = $d->addDay()) {
            $days[$d->toDateString()] = ['date' => $d->toDateString(), 'registrations' => 0, 'qualified' => 0];
        }
        foreach (PlatformReferral::query()->whereBetween('registered_at', [$from, $to])->pluck('registered_at') as $at) {
            $key = CarbonImmutable::instance($at)->setTimezone($tz)->toDateString();
            if (isset($days[$key])) {
                $days[$key]['registrations']++;
            }
        }
        foreach (PlatformReferral::query()->whereBetween('qualified_at', [$from, $to])->pluck('qualified_at') as $at) {
            $key = CarbonImmutable::instance($at)->setTimezone($tz)->toDateString();
            if (isset($days[$key])) {
                $days[$key]['qualified']++;
            }
        }

        return array_values($days);
    }
}

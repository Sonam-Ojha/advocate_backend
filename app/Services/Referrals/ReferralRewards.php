<?php

namespace App\Services\Referrals;

use App\Enums\PlatformReferralStatus;
use App\Enums\PlatformRole;
use App\Enums\ReferralRewardStatus;
use App\Enums\ReferralRewardType;
use App\Enums\UserStatus;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\ReferralReward;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The only place platform referral rewards are created, granted, expired and revoked (Phase 17 D13). Each step runs in a
 * transaction with the referral (and the referrer) locked, re-reads the status after the lock, and relies on the unique
 * (referral, beneficiary, type) index, so running the hourly command twice or at the same time never grants twice.
 */
class ReferralRewards
{
    public const QUALIFIED = 'qualified';

    public const REJECTED = 'rejected';

    public const WAITING = 'waiting';

    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly ReferralSettings $settings,
        private readonly ReferralRules $rules,
        private readonly ReferralRewardEffects $effects,
        private readonly ReferralNotices $notices,
        private readonly AdminAudit $audit,
    ) {}

    /**
     * Evaluates one registered referral against the abuse checks, the qualification rule and the limits; a qualified one
     * gets its reward rows and they are applied. Returns one of the constants above.
     */
    public function evaluate(PlatformReferral $referral, ?ReferralSetting $settings = null): string
    {
        $settings ??= $this->settings->current();
        $granted = [];

        $result = DB::transaction(function () use ($referral, $settings, &$granted) {
            $row = PlatformReferral::query()->whereKey($referral->id)->lockForUpdate()->first();
            if ($row === null || $row->status !== PlatformReferralStatus::Registered) {
                return self::SKIPPED;
            }
            // Serialises the referrer's limit count between concurrent runs (MySQL row lock; SQLite has one writer).
            $referrer = User::query()->whereKey($row->referrer_id)->lockForUpdate()->first();
            $referee = User::query()->find($row->referee_id);
            if ($referrer === null || $referee === null) {
                return self::SKIPPED;
            }
            $now = CarbonImmutable::now();
            if ($referrer->status !== UserStatus::Active || $referee->status !== UserStatus::Active) {
                $row->forceFill(['last_checked_at' => $now])->save();

                return self::WAITING;
            }

            // The referee may have verified a phone number since registering: compare the current hashes.
            $row->referee_phone_hash = ReferralRules::phoneHash($referee->phone_verified_at !== null ? $referee->phone : null) ?? $row->referee_phone_hash;
            $row->referee_email_hash = ReferralRules::emailHash($referee->email) ?? $row->referee_email_hash;
            $reason = $this->rules->abuse($referrer, $referee, $row->referee_phone_hash, $row->referee_email_hash, $row->id)
                ?? (! $this->rules->roleEligible($referee, $settings, $this->settings) ? ReferralRules::ROLE_NOT_ELIGIBLE : null);
            if ($reason !== null) {
                return $this->reject($row, $reason, $now);
            }
            if (! $this->rules->qualifies($referee, $settings)) {
                $row->forceFill(['last_checked_at' => $now])->save();

                return self::WAITING;
            }
            if (($reason = $this->limitReached($row, $settings)) !== null) {
                return $this->reject($row, $reason, $now);
            }

            $row->forceFill(['status' => PlatformReferralStatus::Qualified, 'qualified_at' => $now, 'last_checked_at' => $now])->save();
            $this->createRewards($row, $referrer, $referee, $settings, $now);
            $granted = $this->applyPending($row);

            return self::QUALIFIED;
        });

        $this->notify($granted);

        return $result;
    }

    /** Retries the pending rewards of a qualified referral (e.g. the advocate has a subscription now). Returns rewards granted. */
    public function retry(PlatformReferral $referral): int
    {
        $granted = DB::transaction(function () use ($referral) {
            $row = PlatformReferral::query()->whereKey($referral->id)->lockForUpdate()->first();

            return $row !== null && $row->status === PlatformReferralStatus::Qualified ? $this->applyPending($row) : [];
        });
        $this->notify($granted);

        return count($granted);
    }

    /** Marks pending rewards past their expiry date as expired. Returns how many. */
    public function expire(): int
    {
        $count = 0;
        ReferralReward::query()->where('status', ReferralRewardStatus::Pending->value)->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())->orderBy('id')->chunkById(200, function ($rows) use (&$count) {
                foreach ($rows as $reward) {
                    $count += DB::transaction(function () use ($reward) {
                        $row = ReferralReward::query()->whereKey($reward->id)->lockForUpdate()->first();
                        if ($row === null || $row->status !== ReferralRewardStatus::Pending) {
                            return 0;
                        }
                        $row->forceFill(['status' => ReferralRewardStatus::Expired])->save();

                        return 1;
                    });
                }
            });

        return $count;
    }

    /**
     * Super Admin: revokes a pending or granted reward (reason required, audited). The value is never edited; what the
     * reward gave is taken back where possible (see ReferralRewardEffects::reverse()).
     */
    public function revoke(ReferralReward $reward, User $admin, string $reason): ReferralReward
    {
        return DB::transaction(function () use ($reward, $admin, $reason) {
            $row = ReferralReward::query()->with('user')->whereKey($reward->id)->lockForUpdate()->firstOrFail();
            if (! in_array($row->status, [ReferralRewardStatus::Pending, ReferralRewardStatus::Granted], true)) {
                throw new \DomainException('reward_not_revocable');
            }
            $before = ['status' => $row->status->value, 'type' => $row->type->value, 'value' => $row->value];
            $reversal = $row->status === ReferralRewardStatus::Granted ? $this->effects->reverse($row, $admin, $reason) : ['reversed' => false];
            $row->forceFill([
                'status' => ReferralRewardStatus::Revoked,
                'revoked_at' => now(),
                'revoked_by' => $admin->id,
                'revoke_reason' => mb_substr($reason, 0, 1000),
                'applied' => [...(array) ($row->applied ?? []), 'reversed' => $reversal['reversed']],
            ])->save();
            $this->audit->record('referrals.reward_revoked', 'referrals', ['type' => 'referral_reward', 'uuid' => $row->uuid],
                $before, ['status' => ReferralRewardStatus::Revoked->value, 'benefit_reversed' => $reversal['reversed']], $reason, actor: $admin);

            return $row;
        });
    }

    private function reject(PlatformReferral $row, string $reason, CarbonImmutable $now): string
    {
        $row->forceFill([
            'status' => PlatformReferralStatus::Rejected, 'rejection_reason' => $reason, 'rejected_at' => $now, 'last_checked_at' => $now,
        ])->save();

        return self::REJECTED;
    }

    private function limitReached(PlatformReferral $row, ReferralSetting $settings): ?string
    {
        $done = [PlatformReferralStatus::Qualified->value, PlatformReferralStatus::Rewarded->value];
        $max = $settings->max_rewards_per_referrer;
        if ($max !== null && PlatformReferral::query()->where('referrer_id', $row->referrer_id)->whereIn('status', $done)->count() >= $max) {
            return ReferralRules::REFERRER_LIMIT;
        }
        if ($row->referral_campaign_id !== null) {
            $campaign = ReferralCampaign::query()->whereKey($row->referral_campaign_id)->lockForUpdate()->first();
            if ($campaign?->max_rewarded_referrals !== null
                && PlatformReferral::query()->where('referral_campaign_id', $campaign->id)->whereIn('status', $done)->count() >= $campaign->max_rewarded_referrals) {
                return ReferralRules::CAMPAIGN_LIMIT;
            }
        }

        return null;
    }

    private function createRewards(PlatformReferral $row, User $referrer, User $referee, ReferralSetting $settings, CarbonImmutable $now): void
    {
        $plan = [
            ['referrer', $referrer, $settings->referrer_reward_type, (int) $settings->referrer_reward_value],
            ['referee', $referee, $settings->referee_reward_type, (int) $settings->referee_reward_value],
        ];
        foreach ($plan as [$beneficiary, $user, $type, $value]) {
            /** @var ReferralRewardType|null $type */
            if ($type === null || $value <= 0 || ($type->advocateOnly() && ! $user->hasRole(PlatformRole::Advocate->value))) {
                continue;
            }
            try {
                ReferralReward::query()->create([
                    'platform_referral_id' => $row->id,
                    'user_id' => $user->id,
                    'beneficiary' => $beneficiary,
                    'type' => $type,
                    'value' => $value,
                    'feature_key' => $type === ReferralRewardType::FeatureAccess ? $settings->reward_feature_key : null,
                    'discount_type' => $type === ReferralRewardType::DiscountCoupon ? ($settings->coupon_discount_type ?? 'percent') : null,
                    'status' => ReferralRewardStatus::Pending,
                    'expires_at' => $now->addDays(max(1, (int) $settings->reward_expiry_days)),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Already there: the unique index keeps one reward per referral, beneficiary and type.
            }
        }
    }

    /**
     * Applies the pending rewards of a referral (locked by the caller). The referral becomes `rewarded` once nothing is
     * pending and at least one reward was granted.
     *
     * @return list<ReferralReward> rewards granted now
     */
    private function applyPending(PlatformReferral $row): array
    {
        $granted = [];
        $rewards = ReferralReward::query()->with('user')->where('platform_referral_id', $row->id)
            ->where('status', ReferralRewardStatus::Pending->value)->lockForUpdate()->get();
        foreach ($rewards as $reward) {
            if ($reward->expires_at !== null && ! $reward->expires_at->isFuture()) {
                $reward->forceFill(['status' => ReferralRewardStatus::Expired])->save();

                continue;
            }
            try {
                $applied = DB::transaction(fn () => $this->effects->apply($reward, $reward->user));
            } catch (RewardNotApplicable $e) {
                $reward->forceFill(['pending_reason' => $e->reason])->save();

                continue;
            }
            $reward->forceFill([
                'status' => ReferralRewardStatus::Granted, 'granted_at' => now(), 'pending_reason' => null, 'applied' => $applied,
            ])->save();
            $granted[] = $reward;
        }

        $statuses = ReferralReward::query()->where('platform_referral_id', $row->id)->pluck('status')->map(fn ($s) => $s instanceof ReferralRewardStatus ? $s : ReferralRewardStatus::from($s));
        $pending = $statuses->contains(ReferralRewardStatus::Pending);
        if (! $pending && $statuses->contains(ReferralRewardStatus::Granted)) {
            $row->forceFill(['status' => PlatformReferralStatus::Rewarded, 'rewarded_at' => now()])->save();
        }

        return $granted;
    }

    /** @param  list<ReferralReward>  $granted */
    private function notify(array $granted): void
    {
        foreach ($granted as $reward) {
            try {
                $this->notices->rewardGranted($reward);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}

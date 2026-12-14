<?php

namespace App\Services\Referrals;

use App\Enums\PlatformRole;
use App\Enums\ReferralQualificationRule;
use App\Models\ReferralSetting;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The platform referral program settings (Phase 17 D13): one `referral_settings` row, off until a Super Admin turns it on.
 * Changes are audited (AdminAudit, module `referrals`). No cash, wallet or withdrawal settings exist.
 */
class ReferralSettings
{
    public function __construct(private readonly AdminAudit $audit) {}

    public function current(): ReferralSetting
    {
        return ReferralSetting::query()->orderBy('id')->first() ?? new ReferralSetting(self::defaults());
    }

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'referrer_reward_type' => null,
            'referrer_reward_value' => 0,
            'referee_reward_type' => null,
            'referee_reward_value' => 0,
            'reward_feature_key' => null,
            'coupon_discount_type' => 'percent',
            'qualification_rule' => ReferralQualificationRule::VerifiedPhoneAndCases,
            'qualification_min_cases' => 1,
            'eligible_referee_roles' => [PlatformRole::Advocate->value],
            'reward_expiry_days' => 30,
            'max_rewards_per_referrer' => null,
            'starts_at' => null,
            'ends_at' => null,
        ];
    }

    /** True when the program is on and inside its start / end dates (new attributions are accepted). */
    public function open(?CarbonInterface $at = null, ?ReferralSetting $settings = null): bool
    {
        $settings ??= $this->current();
        $at ??= CarbonImmutable::now();

        return $settings->enabled
            && ($settings->starts_at === null || $settings->starts_at->lte($at))
            && ($settings->ends_at === null || $settings->ends_at->gt($at));
    }

    /** @return list<string> */
    public function eligibleRoles(ReferralSetting $settings): array
    {
        $roles = array_values(array_intersect((array) ($settings->eligible_referee_roles ?? []), [PlatformRole::Advocate->value, PlatformRole::Client->value]));

        return $roles === [] ? [PlatformRole::Advocate->value] : $roles;
    }

    /** @param  array<string, mixed>  $data  validated by the admin controller */
    public function update(array $data, ?string $reason, User $actor): ReferralSetting
    {
        return DB::transaction(function () use ($data, $reason, $actor) {
            $row = ReferralSetting::query()->orderBy('id')->lockForUpdate()->first() ?? new ReferralSetting(self::defaults());
            $before = $row->exists ? $this->payload($row) : null;
            $row->fill([...$data, 'updated_by' => $actor->id])->save();
            $this->audit->record('referrals.settings_updated', 'referrals', ['type' => 'referral_settings', 'uuid' => null],
                $before, $this->payload($row), $reason, actor: $actor);

            return $row;
        });
    }

    /** @return array<string, mixed> */
    public function payload(ReferralSetting $settings): array
    {
        return [
            'enabled' => (bool) $settings->enabled,
            'open' => $this->open(settings: $settings),
            'referrer_reward_type' => $settings->referrer_reward_type?->value,
            'referrer_reward_value' => (int) $settings->referrer_reward_value,
            'referee_reward_type' => $settings->referee_reward_type?->value,
            'referee_reward_value' => (int) $settings->referee_reward_value,
            'reward_feature_key' => $settings->reward_feature_key,
            'coupon_discount_type' => $settings->coupon_discount_type ?? 'percent',
            'qualification_rule' => $settings->qualification_rule?->value ?? ReferralQualificationRule::VerifiedPhoneAndCases->value,
            'qualification_min_cases' => (int) $settings->qualification_min_cases,
            'eligible_referee_roles' => $this->eligibleRoles($settings),
            'reward_expiry_days' => (int) $settings->reward_expiry_days,
            'max_rewards_per_referrer' => $settings->max_rewards_per_referrer,
            'starts_at' => $settings->starts_at?->toIso8601String(),
            'ends_at' => $settings->ends_at?->toIso8601String(),
            'updated_at' => $settings->updated_at?->toIso8601String(),
        ];
    }
}

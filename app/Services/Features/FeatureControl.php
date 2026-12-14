<?php

namespace App\Services\Features;

use App\Enums\FeatureChangeType;
use App\Enums\FeatureOverrideScope;
use App\Models\FeatureOverride;
use App\Models\FeatureSetting;
use App\Models\FeatureSettingChange;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of feature control (Phase 16, D5): global settings and overrides. Every change writes one history row
 * (`feature_setting_changes`), one admin audit entry, and replaces the FeatureGate cache version after the commit.
 * Nothing here deletes user data: a feature that is off is hidden and refused, its data stays.
 */
class FeatureControl
{
    /** Reason prefix of overrides made by platform referral rewards (Phase 17). */
    public const REWARD_REASON_PREFIX = 'Platform referral reward';

    public function __construct(
        private readonly FeatureGate $gate,
        private readonly AdminAudit $audit,
    ) {}

    /**
     * Phase 18: also `beta` and the coming-soon labels `coming_soon_en` / `coming_soon_hi` (null or '' = none).
     *
     * @param  array{enabled?: bool|null, requires_verification?: bool, beta?: bool, coming_soon_en?: ?string, coming_soon_hi?: ?string}  $changes  `enabled` null = back to the .env default
     */
    public function updateSetting(string $key, array $changes, string $reason, User $actor): FeatureSetting
    {
        $row = DB::transaction(function () use ($key, $changes, $reason, $actor) {
            $row = FeatureSetting::query()->firstOrNew(['feature_key' => $key]);
            $before = [
                'enabled' => $row->exists ? $row->enabled : null, 'requires_verification' => (bool) $row->requires_verification,
                'beta' => (bool) $row->beta, 'coming_soon_en' => $row->coming_soon_en, 'coming_soon_hi' => $row->coming_soon_hi,
            ];
            if (array_key_exists('enabled', $changes)) {
                $row->enabled = $changes['enabled'];
            }
            if (array_key_exists('requires_verification', $changes)) {
                $row->requires_verification = (bool) $changes['requires_verification'];
            }
            if (array_key_exists('beta', $changes)) {
                $row->beta = (bool) $changes['beta'];
            }
            foreach (['coming_soon_en', 'coming_soon_hi'] as $label) {
                if (array_key_exists($label, $changes)) {
                    $row->{$label} = is_string($changes[$label]) && trim($changes[$label]) !== '' ? trim($changes[$label]) : null;
                }
            }
            $row->requires_verification = (bool) $row->requires_verification;
            $row->beta = (bool) $row->beta;
            $row->updated_by = $actor->id;
            $row->save();
            $after = [
                'enabled' => $row->enabled, 'requires_verification' => $row->requires_verification,
                'beta' => $row->beta, 'coming_soon_en' => $row->coming_soon_en, 'coming_soon_hi' => $row->coming_soon_hi,
            ];

            $this->history($key, FeatureChangeType::Setting, null, $before, $after, $reason, $actor);
            $this->audit->record('features.update', 'features', ['type' => 'feature', 'uuid' => null],
                ['feature' => $key, ...$before], ['feature' => $key, ...$after], $reason, actor: $actor);

            return $row;
        });
        $this->gate->flush();

        return $row;
    }

    /** Adds the override for this target, or replaces the one it already has. */
    public function putOverride(
        string $key,
        FeatureOverrideScope $scope,
        User|SubscriptionPlan|string $target,
        bool $enabled,
        string $reason,
        ?CarbonInterface $expiresAt,
        User $actor,
    ): FeatureOverride {
        [$targetKey, $columns] = match ($scope) {
            FeatureOverrideScope::User => ['user:'.$target->id, ['target_user_id' => $target->id, 'target_role' => null, 'target_plan_id' => null]],
            FeatureOverrideScope::Role => ['role:'.$target, ['target_user_id' => null, 'target_role' => $target, 'target_plan_id' => null]],
            FeatureOverrideScope::Plan => ['plan:'.$target->id, ['target_user_id' => null, 'target_role' => null, 'target_plan_id' => $target->id]],
        };

        $override = DB::transaction(function () use ($key, $scope, $targetKey, $columns, $enabled, $reason, $expiresAt, $actor) {
            $override = FeatureOverride::query()->where('feature_key', $key)->where('target_key', $targetKey)->lockForUpdate()->first();
            $before = $override !== null ? $this->snapshot($override) : null;
            $override ??= new FeatureOverride(['feature_key' => $key, 'target_key' => $targetKey, 'created_by' => $actor->id]);
            $override->fill([
                ...$columns,
                'scope' => $scope,
                'enabled' => $enabled,
                'reason' => $reason,
                'expires_at' => $expiresAt?->toImmutable()->utc(),
                'updated_by' => $actor->id,
            ])->save();
            $after = $this->snapshot($override);

            $this->history($key, $before === null ? FeatureChangeType::OverrideAdded : FeatureChangeType::OverrideUpdated, $scope, $before, $after, $reason, $actor);
            $this->audit->record($before === null ? 'features.override_added' : 'features.override_updated', 'features',
                ['type' => 'feature_override', 'uuid' => $override->uuid], $before, $after, $reason, actor: $actor);

            return $override;
        });
        $this->gate->flush();

        return $override;
    }

    public function removeOverride(FeatureOverride $override, string $reason, User $actor): void
    {
        DB::transaction(function () use ($override, $reason, $actor) {
            $before = $this->snapshot($override);
            $this->history($override->feature_key, FeatureChangeType::OverrideRemoved, $override->scope, $before, null, $reason, $actor);
            $this->audit->record('features.override_removed', 'features', ['type' => 'feature_override', 'uuid' => $override->uuid],
                $before, null, $reason, actor: $actor);
            $override->delete();
        });
        $this->gate->flush();
    }

    /**
     * Phase 17 (platform referral rewards, docs/REFERRAL_AND_REWARDS.md): sets the user's time-limited "on" override made by a
     * reward (no admin actor; history row written, no admin audit entry unless an admin `$actor` is given), or removes it when
     * `$until` is not in the future. It never replaces an override an admin made that is still in force: returns false then.
     */
    public function setRewardOverride(string $key, User $target, CarbonInterface $until, string $reason, ?User $actor = null): bool|FeatureOverride
    {
        $targetKey = 'user:'.$target->id;
        $result = DB::transaction(function () use ($key, $target, $targetKey, $until, $reason, $actor) {
            $override = FeatureOverride::query()->where('feature_key', $key)->where('target_key', $targetKey)->lockForUpdate()->first();
            if ($override !== null && ! $this->isRewardOverride($override) && ($override->expires_at === null || $override->expires_at->isFuture())) {
                return false;
            }
            $before = $override !== null ? $this->snapshot($override) : null;
            if (! $until->isFuture()) {
                if ($override !== null) {
                    $this->history($key, FeatureChangeType::OverrideRemoved, FeatureOverrideScope::User, $before, null, $reason, $actor);
                    $override->delete();
                }

                return true;
            }
            $override ??= new FeatureOverride(['feature_key' => $key, 'target_key' => $targetKey]);
            $override->fill([
                'target_user_id' => $target->id, 'target_role' => null, 'target_plan_id' => null,
                'scope' => FeatureOverrideScope::User,
                'enabled' => true,
                'reason' => self::REWARD_REASON_PREFIX.' '.$reason,
                'expires_at' => $until->toImmutable()->utc(),
                'created_by' => null,
                'updated_by' => $actor?->id,
            ])->save();
            $this->history($key, $before === null ? FeatureChangeType::OverrideAdded : FeatureChangeType::OverrideUpdated,
                FeatureOverrideScope::User, $before, $this->snapshot($override), $override->reason, $actor);

            return $override;
        });
        $this->gate->flush();

        return $result;
    }

    /** An override made by a platform referral reward (never by an admin). */
    public function isRewardOverride(FeatureOverride $override): bool
    {
        return $override->created_by === null && str_starts_with((string) $override->reason, self::REWARD_REASON_PREFIX);
    }

    /**
     * Account-level description of an override (no names: the target is a uuid, a role or a plan code).
     *
     * @return array<string, mixed>
     */
    public function snapshot(FeatureOverride $override): array
    {
        return [
            'feature' => $override->feature_key,
            'scope' => $override->scope->value,
            'target' => match ($override->scope) {
                FeatureOverrideScope::User => $override->targetUser?->uuid,
                FeatureOverrideScope::Role => $override->target_role,
                FeatureOverrideScope::Plan => $override->targetPlan?->uuid,
            },
            'enabled' => $override->enabled,
            'expires_at' => $override->expires_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function history(string $key, FeatureChangeType $change, ?FeatureOverrideScope $scope, ?array $before, ?array $after, string $reason, ?User $actor): void
    {
        FeatureSettingChange::query()->create([
            'feature_key' => $key,
            'change' => $change,
            'scope' => $scope?->value,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'changed_by' => $actor?->id,
            'created_at' => now(),
        ]);
    }
}

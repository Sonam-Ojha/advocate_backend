<?php

namespace App\Services\Features;

use App\Enums\AccessStatus;
use App\Enums\AdvocateVerificationStatus;
use App\Enums\FeatureOverrideScope;
use App\Enums\PlatformRole;
use App\Models\FeatureOverride;
use App\Models\FeatureSetting;
use App\Models\User;
use App\Services\Billing\SubscriptionAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The only reader of feature switches (Phase 16, D5; docs/FEATURE_CONTROL.md). Registry = the keys of
 * config('legalworkspace.features') (the .env values are the defaults). Precedence, deterministic:
 *
 *  1. global off (the Super Admin's setting, else the .env default) → off for everyone;
 *  2. an unexpired user override; else 3. a role override (advocate / client); else 4. a plan override (the advocate's
 *     current plan, from SubscriptionAccess); else 5. on;
 *  6. `requires_verification`: still off (reason `verification_required`) for an advocate whose
 *     advocate_profiles.verification_status is not verified.
 *
 * Phase 18 (D8): a feature in **beta** is on only for people with an unexpired, enabled user override (the beta list); role and
 * plan overrides do not open it (reason `beta`). Coming-soon labels (en + hi) are shown in place of "unavailable" while it is off.
 *
 * Settings and overrides are cached under a version key that every change replaces (FeatureControl calls `flush()`), so a
 * change applies on the next request in every process. Plan entitlements (Phase 11, PlanFeature) still apply on their own.
 * Turning a feature off hides and refuses it; it never deletes data. Security controls are not features.
 */
class FeatureGate
{
    /** Features the server enforces (routes `feature:<key>` or a service check); only these can be switched by an admin. */
    public const CONTROLLABLE = ['ai_assistant', 'billing', 'network', 'court_tracker', 'messaging', 'community'];

    public const REASON_DISABLED = 'disabled';

    public const REASON_RESTRICTED = 'restricted';

    public const REASON_VERIFICATION = 'verification_required';

    /** Phase 18: the feature is in beta and this person is not on the beta list. */
    public const REASON_BETA = 'beta';

    private const VERSION_KEY = 'legalworkspace:features:version';

    private const DATA_KEY = 'legalworkspace:features:data:';

    /** Cached data lives at most this long, even if a version key is lost. */
    private const TTL_SECONDS = 600;

    /**
     * Data of the current version, shared by every instance of this process (a version read per check, one load per version).
     *
     * @var array{version: string, data: array<string, mixed>}|null
     */
    private static ?array $memo = null;

    public function __construct(private readonly SubscriptionAccess $subscriptions) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_values(array_map('strval', array_keys((array) config('legalworkspace.features', []))));
    }

    public function exists(string $key): bool
    {
        return in_array($key, $this->keys(), true);
    }

    public function controllable(string $key): bool
    {
        return in_array($key, self::CONTROLLABLE, true) && $this->exists($key);
    }

    public function envDefault(string $key): bool
    {
        return (bool) config("legalworkspace.features.{$key}", false);
    }

    /** The saved global value (null = .env default) and the verification requirement. */
    public function setting(string $key): array
    {
        $row = $this->data()['settings'][$key] ?? null;

        return [
            'enabled' => $this->controllable($key) ? ($row['enabled'] ?? null) : null,
            'requires_verification' => $this->controllable($key) && (bool) ($row['requires_verification'] ?? false),
            'beta' => $this->controllable($key) && (bool) ($row['beta'] ?? false),
            'coming_soon_en' => $row['coming_soon_en'] ?? null,
            'coming_soon_hi' => $row['coming_soon_hi'] ?? null,
        ];
    }

    /** On for anyone at all (no user context: scheduled jobs, the public configuration). */
    public function globallyEnabled(string $key): bool
    {
        if (! $this->exists($key)) {
            return false;
        }

        return $this->setting($key)['enabled'] ?? $this->envDefault($key);
    }

    /** @return array<string, bool> */
    public function globalStates(): array
    {
        $states = [];
        foreach ($this->keys() as $key) {
            $states[$key] = $this->globallyEnabled($key);
        }

        return $states;
    }

    public function enabled(string $key, ?User $user = null): bool
    {
        return $this->state($key, $user)['enabled'];
    }

    /**
     * `source`: default (.env) | global | user | role | plan | verification. `reason` (when off): disabled | restricted |
     * verification_required.
     *
     * @param  (callable(): ?int)|null  $planId  memoised plan lookup (forUser)
     * @return array{enabled: bool, reason: string|null, source: string}
     */
    public function state(string $key, ?User $user = null, ?callable $planId = null): array
    {
        if (! $this->exists($key)) {
            return ['enabled' => false, 'reason' => self::REASON_DISABLED, 'source' => 'default'];
        }
        $setting = $this->setting($key);
        $globalSource = $setting['enabled'] === null ? 'default' : 'global';
        if (! ($setting['enabled'] ?? $this->envDefault($key))) {
            return ['enabled' => false, 'reason' => self::REASON_DISABLED, 'source' => $globalSource];
        }
        if ($user === null) {
            return ['enabled' => true, 'reason' => null, 'source' => $globalSource];
        }

        $override = $this->controllable($key) ? $this->override($key, $user, $planId ?? fn () => $this->planId($user)) : null;
        if ($setting['beta'] && ($override === null || $override['scope'] !== FeatureOverrideScope::User->value || ! $override['enabled'])) {
            return ['enabled' => false, 'reason' => self::REASON_BETA, 'source' => 'beta'];
        }
        if ($override !== null && ! $override['enabled']) {
            return ['enabled' => false, 'reason' => self::REASON_RESTRICTED, 'source' => $override['scope']];
        }
        if ($setting['requires_verification'] && $this->unverifiedAdvocate($user)) {
            return ['enabled' => false, 'reason' => self::REASON_VERIFICATION, 'source' => 'verification'];
        }

        return ['enabled' => true, 'reason' => null, 'source' => $override['scope'] ?? $globalSource];
    }

    /**
     * Every feature for one person (auth/me `data.features`, the admin preview with sources).
     *
     * @return array<string, array{enabled: bool, reason: string|null, source: string}>
     */
    public function forUser(User $user): array
    {
        $plan = false;
        $planId = function () use (&$plan, $user) {
            if ($plan === false) {
                $plan = $this->planId($user);
            }

            return $plan;
        };

        $states = [];
        foreach ($this->keys() as $key) {
            $states[$key] = $this->state($key, $user, $planId);
        }

        return $states;
    }

    /**
     * Phase 18 (D8): coming-soon labels in one language (Hindi falls back to English), only for features that are off for
     * everyone or in beta.
     *
     * @return array<string, string>
     */
    public function comingSoonLabels(string $locale): array
    {
        $labels = [];
        foreach ($this->keys() as $key) {
            $setting = $this->setting($key);
            $label = $locale === 'hi' ? ($setting['coming_soon_hi'] ?: $setting['coming_soon_en']) : $setting['coming_soon_en'];
            if (is_string($label) && $label !== '' && (! $this->globallyEnabled($key) || $setting['beta'])) {
                $labels[$key] = $label;
            }
        }

        return $labels;
    }

    /** Called after every change: the next read in any process loads the new settings. */
    public function flush(): void
    {
        Cache::forever(self::VERSION_KEY, (string) Str::uuid());
        self::$memo = null;
    }

    /**
     * The first unexpired override for this person: user, then role, then plan.
     *
     * @param  callable(): ?int  $planId
     * @return array{enabled: bool, scope: string}|null
     */
    private function override(string $key, User $user, callable $planId): ?array
    {
        $overrides = $this->data()['overrides'][$key] ?? null;
        if ($overrides === null) {
            return null;
        }
        $now = now()->getTimestamp();
        $active = fn (?array $row) => $row !== null && ($row['expires_at'] === null || $row['expires_at'] > $now) ? $row : null;

        if ($row = $active($overrides['user'][$user->id] ?? null)) {
            return ['enabled' => $row['enabled'], 'scope' => FeatureOverrideScope::User->value];
        }
        foreach ([PlatformRole::Advocate, PlatformRole::Client] as $role) {
            if (isset($overrides['role'][$role->value]) && $user->hasRole($role->value) && ($row = $active($overrides['role'][$role->value]))) {
                return ['enabled' => $row['enabled'], 'scope' => FeatureOverrideScope::Role->value];
            }
        }
        if (! empty($overrides['plan'])) {
            $plan = $planId();
            if ($plan !== null && ($row = $active($overrides['plan'][$plan] ?? null))) {
                return ['enabled' => $row['enabled'], 'scope' => FeatureOverrideScope::Plan->value];
            }
        }

        return null;
    }

    /** The plan of a running trial, paid period or grace period; never starts a trial. */
    private function planId(User $user): ?int
    {
        $state = $this->subscriptions->for($user, startTrial: false);
        if ($state === null || ! in_array($state->status, [AccessStatus::Trial, AccessStatus::Active, AccessStatus::Grace], true)) {
            return null;
        }

        return $state->plan?->id;
    }

    private function unverifiedAdvocate(User $user): bool
    {
        return $user->hasRole(PlatformRole::Advocate->value)
            && $user->advocateProfile?->verification_status !== AdvocateVerificationStatus::Verified;
    }

    /** @return array{settings: array<string, array<string, mixed>>, overrides: array<string, array<string, array<int|string, array<string, mixed>>>>} */
    private function data(): array
    {
        $version = Cache::get(self::VERSION_KEY);
        if (! is_string($version)) {
            // No version yet (new or cleared cache): start one, so data of an earlier cache is never reused.
            Cache::add(self::VERSION_KEY, $new = (string) Str::uuid());
            $version = (string) Cache::get(self::VERSION_KEY, $new);
        }
        if (self::$memo !== null && self::$memo['version'] === $version) {
            return self::$memo['data'];
        }

        try {
            $data = Cache::remember(self::DATA_KEY.$version, self::TTL_SECONDS, fn () => $this->load());
        } catch (QueryException) {
            // Before the Phase 16 migration has run: the .env defaults apply (nothing cached).
            return ['settings' => [], 'overrides' => []];
        }
        self::$memo = ['version' => $version, 'data' => $data];

        return $data;
    }

    /** @return array{settings: array<string, array<string, mixed>>, overrides: array<string, array<string, array<int|string, array<string, mixed>>>>} */
    private function load(): array
    {
        $settings = [];
        foreach (FeatureSetting::query()->get() as $row) {
            $settings[$row->feature_key] = [
                'enabled' => $row->enabled, 'requires_verification' => $row->requires_verification,
                'beta' => (bool) $row->beta, 'coming_soon_en' => $row->coming_soon_en, 'coming_soon_hi' => $row->coming_soon_hi,
            ];
        }

        $overrides = [];
        foreach (FeatureOverride::query()->get() as $row) {
            $target = match ($row->scope) {
                FeatureOverrideScope::User => $row->target_user_id,
                FeatureOverrideScope::Role => $row->target_role,
                FeatureOverrideScope::Plan => $row->target_plan_id,
            };
            if ($target === null) {
                continue;
            }
            $overrides[$row->feature_key][$row->scope->value][$target] = [
                'enabled' => $row->enabled,
                'expires_at' => $row->expires_at?->getTimestamp(),
            ];
        }

        return ['settings' => $settings, 'overrides' => $overrides];
    }
}

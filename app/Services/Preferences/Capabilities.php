<?php

namespace App\Services\Preferences;

use App\Enums\ChamberPermission;
use App\Enums\DashboardModule;
use App\Enums\Permission;
use App\Enums\PlanFeature;
use App\Enums\UnavailableReason;
use App\Models\User;
use App\Services\Billing\AccessState;
use App\Services\Features\FeatureGate;
use App\Services\Practice\PracticeContext;

/**
 * What the signed-in person can use right now (Phase 15): their role, the selected practice
 * (X-Practice, through PracticeAccess) with its permissions, the subscription state
 * (SubscriptionAccess) and the installation's feature switches. Built once per request by
 * CapabilityResolver; the registries only read it. It never grants anything the endpoints
 * themselves would refuse: it mirrors their checks so the clients can hide or disable items.
 */
final class Capabilities
{
    public const ADVOCATE = 'advocate';

    public const CLIENT = 'client';

    public const ADMIN = 'admin';

    public function __construct(
        public readonly User $user,
        public readonly string $role,
        public readonly ?PracticeContext $practice,
        public readonly ?AccessState $subscription,
    ) {}

    public function isAdvocate(): bool
    {
        return $this->role === self::ADVOCATE;
    }

    public function isClient(): bool
    {
        return $this->role === self::CLIENT;
    }

    /** A feature switch for this person (FeatureGate: global setting, overrides, verification; Phase 16). */
    public function feature(string $key): bool
    {
        return app(FeatureGate::class)->enabled($key, $this->user);
    }

    public function can(ChamberPermission $permission): bool
    {
        return $this->practice !== null && $this->practice->can($permission);
    }

    public function hasPermission(Permission $permission): bool
    {
        return $this->user->can($permission->value);
    }

    /** False in subscription read-only mode (writes are refused with 402). */
    public function canWrite(): bool
    {
        return $this->subscription === null || ! $this->subscription->readOnly;
    }

    /** Whether a write needing this premium feature would pass the subscription middleware. */
    public function plan(PlanFeature $feature): bool
    {
        if ($this->subscription === null || ! $this->subscription->enforced) {
            return true;
        }

        return ! $this->subscription->readOnly && $this->subscription->has($feature);
    }

    /**
     * Runs the checks in order and reports the first that fails.
     *
     * @param  array{feature?: string, practice?: bool, chamber?: ChamberPermission, permission?: Permission, write?: bool, plan?: PlanFeature}  $needs
     * @return array{available: bool, module: string|null, reason: string|null}
     */
    public function check(?DashboardModule $module, array $needs = []): array
    {
        $reason = match (true) {
            isset($needs['feature']) && ! $this->feature($needs['feature']) => UnavailableReason::FeatureOff,
            isset($needs['permission']) && ! $this->hasPermission($needs['permission']) => UnavailableReason::Permission,
            ($needs['practice'] ?? false) && $this->practice === null => UnavailableReason::NoPractice,
            isset($needs['chamber']) && ! $this->can($needs['chamber']) => UnavailableReason::Permission,
            ($needs['write'] ?? false) && ! $this->canWrite() => UnavailableReason::Subscription,
            isset($needs['plan']) && ! $this->plan($needs['plan']) => UnavailableReason::Subscription,
            default => null,
        };

        return $reason === null
            ? ['available' => true, 'module' => null, 'reason' => null]
            : ['available' => false, 'module' => $module?->value, 'reason' => $reason->value];
    }
}

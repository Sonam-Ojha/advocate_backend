<?php

namespace App\Services\Preferences;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Services\Billing\SubscriptionAccess;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;

/**
 * Builds Capabilities for a user, memoized per request object (services are reused between
 * requests by the router and in tests, so the memo never outlives the request).
 */
class CapabilityResolver
{
    /** @var \WeakMap<object, array<int, Capabilities>> */
    private \WeakMap $resolved;

    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly SubscriptionAccess $subscriptions,
    ) {
        $this->resolved = new \WeakMap;
    }

    public static function roleOf(User $user): string
    {
        return match (true) {
            $user->hasRole(PlatformRole::Advocate->value) => Capabilities::ADVOCATE,
            $user->hasRole(PlatformRole::Client->value) => Capabilities::CLIENT,
            default => Capabilities::ADMIN,
        };
    }

    /**
     * @param  PracticeContext|false|null  $practice  a context the caller already resolved through
     *                                                PracticeAccess (null = none); false = resolve it here
     */
    public function for(User $user, PracticeContext|false|null $practice = false): Capabilities
    {
        $request = request();
        $memo = $this->resolved[$request] ?? [];
        if (isset($memo[$user->id])) {
            return $memo[$user->id];
        }

        $role = self::roleOf($user);
        $advocate = $role === Capabilities::ADVOCATE;
        $capabilities = new Capabilities(
            $user,
            $role,
            $advocate ? ($practice === false ? $this->practice->contextOrNull($user) : $practice) : null,
            $advocate ? $this->subscriptions->for($user) : null,
        );
        $memo[$user->id] = $capabilities;
        $this->resolved[$request] = $memo;

        return $capabilities;
    }
}

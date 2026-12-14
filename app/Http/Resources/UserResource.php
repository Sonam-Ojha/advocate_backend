<?php

namespace App\Http\Resources;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminSession;
use App\Services\Auth\AuthSession;
use App\Services\Billing\SubscriptionAccess;
use App\Services\Features\FeatureGate;
use App\Services\Preferences\Preferences;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public representation of the signed-in user. Never includes the internal
 * id, password hash or tokens.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;
        $isAdvocate = $user->hasRole(PlatformRole::Advocate->value);

        return [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'phone_verified_at' => $user->phone_verified_at?->toIso8601String(),
            'locale' => $user->preferred_locale ?: config('app.locale'),
            'status' => $user->status?->value,
            'has_password' => $user->hasPassword(),
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
            'advocate_profile' => $isAdvocate ? [
                'enrollment_number' => $user->advocateProfile?->enrollment_number,
                'bar_council' => $user->advocateProfile?->bar_council,
                'verification_status' => $user->advocateProfile?->verification_status?->value ?? 'unverified',
            ] : null,
            // Phase 11: access summary for advocates (read-only banner, renewal prompts); null for other roles.
            'subscription' => $isAdvocate ? app(SubscriptionAccess::class)->for($user)?->toArray() : null,
            // Phase 15: applied by the clients at start-up (the full set is GET /account/preferences).
            'preferences' => app(Preferences::class)->display($user),
            // Phase 16: every feature for this person {key: {enabled, reason}} (FeatureGate; reason disabled | restricted | verification_required).
            'features' => array_map(fn (array $state) => ['enabled' => $state['enabled'], 'reason' => $state['reason']], app(FeatureGate::class)->forUser($user)),
            // Phase 16: Super Admin console access — web sessions only (the app never sees it, D12).
            'admin' => $this->admin($request, $user),
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function admin(Request $request, User $user): ?array
    {
        if (! AuthSession::isWebRequest($request)) {
            return null;
        }
        $summary = app(AdminAccess::class)->summary($user);
        if ($summary === null) {
            return null;
        }
        $session = app(AdminSession::class);
        $summary['session_active'] = $session->valid($request, $user, touch: false);
        $summary['reauth_fresh'] = $session->recentlyReauthenticated($request);
        // Phase 19 (D2): {required, enabled, passed, pending, recovery_codes_left}; the console opens only when passed.
        $summary['two_factor'] = $session->twoFactorState($request, $user);

        return $summary;
    }
}

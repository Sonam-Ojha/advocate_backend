<?php

namespace App\Services\Billing;

use App\Enums\ComplimentaryType;
use App\Models\ComplimentaryAccess;
use App\Models\User;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The platform-wide complimentary access list and its figures (Phase 16, docs/COMPLIMENTARY_ACCESS.md). Read-only: grant,
 * change, revoke and reactivate stay in ComplimentaryAccessManager (Phase 11 endpoints). Every row is one grant (history
 * included); its status is computed from the dates: active | scheduled | expired | revoked.
 */
class ComplimentaryDirectory
{
    public const STATUSES = ['active', 'scheduled', 'expired', 'revoked'];

    public function __construct(private readonly BillingSettings $settings) {}

    /**
     * @param  array{search?: string|null, status?: string|null, type?: string|null, expiring_within?: int|null, granted_by?: int|null}  $filters
     * @return Builder<ComplimentaryAccess>
     */
    public function query(array $filters): Builder
    {
        $now = CarbonImmutable::now();
        $query = ComplimentaryAccess::query()->with(['user', 'grantedBy', 'revokedBy', 'plan']);

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->whereHas('user', fn (Builder $q) => Like::any($q, ['users.name', 'users.email', 'users.phone'], $search));
        }
        match ($filters['status'] ?? null) {
            'active' => $query->current(),
            'scheduled' => $query->whereNull('revoked_at')->where('starts_at', '>', $now),
            'expired' => $query->whereNull('revoked_at')->whereNotNull('expires_at')->where('expires_at', '<=', $now),
            'revoked' => $query->whereNotNull('revoked_at'),
            default => null,
        };
        if (isset($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (isset($filters['expiring_within'])) {
            $query->current()->whereNotNull('expires_at')->where('expires_at', '<=', $now->addDays((int) $filters['expiring_within']));
        }
        if (isset($filters['granted_by'])) {
            $query->where('granted_by', $filters['granted_by']);
        }

        return $query;
    }

    /** @return array<string, int> */
    public function stats(): array
    {
        $now = CarbonImmutable::now();
        $current = fn () => ComplimentaryAccess::query()->current();
        $expiring = fn (int $days) => $current()->whereNotNull('expires_at')->where('expires_at', '<=', $now->addDays($days))->count();

        return [
            'active' => $current()->count(),
            'advocates' => $current()->distinct()->count('user_id'),
            'lifetime' => $current()->where('type', ComplimentaryType::Lifetime->value)->count(),
            'temporary' => $current()->where('type', ComplimentaryType::Temporary->value)->count(),
            'expiring_7_days' => $expiring(7),
            'expiring_30_days' => $expiring(30),
            'scheduled' => ComplimentaryAccess::query()->whereNull('revoked_at')->where('starts_at', '>', $now)->count(),
            'expired' => ComplimentaryAccess::query()->whereNull('revoked_at')->whereNotNull('expires_at')->where('expires_at', '<=', $now)->count(),
            'revoked' => ComplimentaryAccess::query()->whereNotNull('revoked_at')->count(),
        ];
    }

    public function status(ComplimentaryAccess $access): string
    {
        $now = CarbonImmutable::now();

        return match (true) {
            $access->revoked_at !== null => 'revoked',
            $access->starts_at->gt($now) => 'scheduled',
            $access->expires_at !== null && $access->expires_at->lte($now) => 'expired',
            default => 'active',
        };
    }

    /**
     * Account-level row: the advocate's account, the grant and who made it (never practice data).
     *
     * @return array<string, mixed>
     */
    public function present(ComplimentaryAccess $access): array
    {
        $person = fn (?User $user) => $user === null ? null : ['uuid' => $user->uuid, 'name' => $user->name];
        $status = $this->status($access);

        return [
            'uuid' => $access->uuid,
            'type' => $access->type->value,
            'status' => $status,
            'starts_at' => $access->starts_at->toIso8601String(),
            'expires_at' => $access->expires_at?->toIso8601String(),
            'days_left' => $status === 'active' && $access->expires_at !== null ? $this->settings->daysUntil($access->expires_at, CarbonImmutable::now()) : null,
            'reason' => $access->reason,
            // Phase 17 D5: null = every feature, no limits; otherwise the plan whose current entitlements apply.
            'plan' => $access->plan === null ? null : ['uuid' => $access->plan->uuid, 'code' => $access->plan->code, 'name' => $access->plan->localizedName()],
            'granted_by' => $person($access->grantedBy),
            'revoked_at' => $access->revoked_at?->toIso8601String(),
            'revoked_by' => $person($access->revokedBy),
            'revoke_reason' => $access->revoke_reason,
            'created_at' => $access->created_at?->toIso8601String(),
            'advocate' => $access->user === null ? null : [
                'uuid' => $access->user->uuid,
                'name' => $access->user->name,
                'email' => $access->user->email,
                'phone' => $access->user->phone,
                'status' => $access->user->status?->value,
            ],
        ];
    }
}

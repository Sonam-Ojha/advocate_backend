<?php

namespace App\Services\Billing;

use App\Enums\PlatformRole;
use App\Enums\SubscriptionStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Advocates by access status for the Super Admin (Phase 11): the same
 * rules as SubscriptionAccess, written as portable SQL (SQLite and MySQL)
 * so lists and counts can be filtered and paginated. Account-level data
 * only.
 */
class SubscriberDirectory
{
    public const STATUSES = [
        'complimentary_lifetime', 'complimentary_temporary', 'trial', 'active', 'grace', 'expired', 'none',
    ];

    public function __construct(private readonly BillingSettings $settings) {}

    /** @return Builder<User> */
    public function advocates(): Builder
    {
        return User::query()->role(PlatformRole::Advocate->value);
    }

    /** @return Builder<User> */
    public function withStatus(string $status, ?CarbonImmutable $now = null): Builder
    {
        $now ??= CarbonImmutable::now();
        $graceCutoff = $now->subDays($this->settings->graceDays());
        $query = $this->advocates();

        $complimentary = fn (?bool $lifetime) => function (QueryBuilder $q) use ($now, $lifetime) {
            $q->selectRaw('1')->from('complimentary_accesses')
                ->whereColumn('complimentary_accesses.user_id', 'users.id')
                ->whereNull('complimentary_accesses.revoked_at')
                ->where('complimentary_accesses.starts_at', '<=', $now);
            match ($lifetime) {
                true => $q->whereNull('complimentary_accesses.expires_at'),
                false => $q->where('complimentary_accesses.expires_at', '>', $now),
                null => $q->where(fn (QueryBuilder $w) => $w->whereNull('complimentary_accesses.expires_at')
                    ->orWhere('complimentary_accesses.expires_at', '>', $now)),
            };
        };
        $subscription = fn (callable $where) => function (QueryBuilder $q) use ($where) {
            $q->selectRaw('1')->from('subscriptions')->whereColumn('subscriptions.user_id', 'users.id');
            $where($q);
        };

        return match ($status) {
            'complimentary_lifetime' => $query->whereExists($complimentary(true)),
            'complimentary_temporary' => $query->whereExists($complimentary(false))->whereNotExists($complimentary(true)),
            'trial' => $query->whereNotExists($complimentary(null))->whereExists($subscription(
                fn (QueryBuilder $q) => $q->where('subscriptions.status', SubscriptionStatus::Trial->value)->where('subscriptions.ends_at', '>', $now))),
            'active' => $query->whereNotExists($complimentary(null))->whereExists($subscription(
                fn (QueryBuilder $q) => $q->where('subscriptions.status', SubscriptionStatus::Active->value)->where('subscriptions.ends_at', '>', $now))),
            'grace' => $query->whereNotExists($complimentary(null))->whereExists($subscription(
                fn (QueryBuilder $q) => $q->where('subscriptions.status', SubscriptionStatus::Active->value)
                    ->where('subscriptions.ends_at', '<=', $now)->where('subscriptions.ends_at', '>', $graceCutoff))),
            'expired' => $query->whereNotExists($complimentary(null))->whereExists($subscription(
                fn (QueryBuilder $q) => $q->where(fn (QueryBuilder $w) => $w
                    ->where(fn (QueryBuilder $t) => $t->where('subscriptions.status', SubscriptionStatus::Trial->value)->where('subscriptions.ends_at', '<=', $now))
                    ->orWhere(fn (QueryBuilder $a) => $a->where('subscriptions.status', SubscriptionStatus::Active->value)->where('subscriptions.ends_at', '<=', $graceCutoff))))),
            'none' => $query->whereNotExists($complimentary(null))->whereNotExists($subscription(fn () => null)),
            default => $query,
        };
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $now = CarbonImmutable::now();
        $counts = ['advocates' => $this->advocates()->count()];
        foreach (self::STATUSES as $status) {
            $counts[$status] = $this->withStatus($status, $now)->count();
        }
        $counts['subscriptions'] = $counts['trial'] + $counts['active'] + $counts['grace'] + $counts['expired'];

        return $counts;
    }
}

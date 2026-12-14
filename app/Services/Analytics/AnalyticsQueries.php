<?php

namespace App\Services\Analytics;

use App\Enums\PlatformRole;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shared query pieces of the business analytics (Phase 17, D1): user filters (role, state, plan, verification), paid plans and
 * paying users, test gateways. Subscriptions and payments are read defensively (only columns that exist since Phase 11), so
 * the reports keep working while groups A and B extend those tables.
 */
final class AnalyticsQueries
{
    /** Subscription statuses that are a running paid period. */
    public const PAID_STATUSES = ['active', 'grace'];

    /** Payment statuses whose money was received (a later refund is subtracted separately). */
    public const RECEIVED_PAYMENT_STATUSES = ['paid', 'refunded', 'partially_refunded'];

    /** @return list<string> */
    public static function productRoles(): array
    {
        return [PlatformRole::Advocate->value, PlatformRole::Client->value];
    }

    /** @return list<string> */
    public static function testGateways(): array
    {
        return array_values(array_map('strval', (array) config('legalworkspace.analytics.test_gateways', ['mock'])));
    }

    public static function minGroup(): int
    {
        return max(1, (int) config('legalworkspace.analytics.min_group_size', 3));
    }

    public static function currency(): string
    {
        return strtoupper((string) config('legalworkspace.analytics.currency', 'INR'));
    }

    /**
     * Restricts $query to users (column $userColumn) holding one of $roles.
     *
     * @param  list<string>  $roles
     */
    public static function whereRole(Builder $query, array $roles, string $userColumn = 'users.id'): Builder
    {
        return $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereColumn('model_has_roles.model_id', $userColumn)
            ->whereIn('roles.name', $roles));
    }

    /**
     * Users (not deleted) matching the report filters: role (advocate | client; default both), state (network profile),
     * plan (code of a running paid plan), verification (advocate profile status). Selects `users.id`.
     *
     * @param  array{role?: ?string, state?: ?string, plan?: ?string, verification?: ?string}  $filters
     */
    public static function users(array $filters, ?CarbonInterface $at = null): Builder
    {
        $at ??= now();
        $query = DB::table('users')->whereNull('users.deleted_at')->select('users.id');
        self::whereRole($query, ($filters['role'] ?? null) ? [$filters['role']] : self::productRoles());
        if (($filters['state'] ?? null) !== null && $filters['state'] !== '') {
            $state = mb_strtolower(trim((string) $filters['state']));
            $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('advocate_network_profiles')
                ->whereColumn('advocate_network_profiles.user_id', 'users.id')->where('advocate_network_profiles.state_key', $state));
        }
        if (($filters['verification'] ?? null) !== null && $filters['verification'] !== '') {
            $status = (string) $filters['verification'];
            $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('advocate_profiles')
                ->whereColumn('advocate_profiles.user_id', 'users.id')->where('advocate_profiles.verification_status', $status));
        }
        if (($filters['plan'] ?? null) !== null && $filters['plan'] !== '') {
            $code = (string) $filters['plan'];
            $query->whereExists(fn (Builder $q) => self::paidSubscriptions($q->selectRaw('1'), $at)
                ->whereColumn('subscriptions.user_id', 'users.id')->where('subscription_plans.code', $code));
        }

        return $query;
    }

    /** Adds `from subscriptions join subscription_plans` limited to running paid periods at $at. */
    public static function paidSubscriptions(Builder $query, CarbonInterface $at): Builder
    {
        return $query->from('subscriptions')
            ->join('subscription_plans', 'subscription_plans.id', '=', 'subscriptions.subscription_plan_id')
            ->whereIn('subscriptions.status', self::PAID_STATUSES)
            ->where(fn (Builder $w) => $w->whereNull('subscriptions.ends_at')->orWhere('subscriptions.ends_at', '>=', $at));
    }

    /**
     * Plan code of each user's running paid period at $at (users without one are left out).
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function paidPlanCodes(array $ids, CarbonInterface $at): array
    {
        if ($ids === [] || ! Schema::hasTable('subscriptions')) {
            return [];
        }

        return self::paidSubscriptions(DB::query(), $at)->whereIn('subscriptions.user_id', $ids)
            ->pluck('subscription_plans.code', 'subscriptions.user_id')
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])->all();
    }

    /**
     * Paying users at $at: advocates with a running paid period (active or grace, with a plan) who have made at least one
     * received payment above zero through a real (non-test) gateway. Complimentary, trial and free-launch access never count.
     */
    public static function payingUsers(CarbonInterface $at): Builder
    {
        $query = self::paidSubscriptions(DB::query(), $at)->select('subscriptions.user_id')->distinct();
        self::whereRole($query, [PlatformRole::Advocate->value], 'subscriptions.user_id');

        return $query->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('payments')
            ->whereColumn('payments.user_id', 'subscriptions.user_id')
            ->whereIn('payments.status', self::RECEIVED_PAYMENT_STATUSES)
            ->where('payments.amount_minor', '>', 0)
            ->whereNotIn('payments.gateway', self::testGateways()));
    }

    /**
     * Groups below the minimum size are merged into one "other" row (privacy, docs/BUSINESS_ANALYTICS.md).
     *
     * @param  list<array{key: string, count: int}>  $rows
     * @return list<array{key: string, count: int, merged?: int}>
     */
    public static function mergeSmall(array $rows): array
    {
        $min = self::minGroup();
        $out = [];
        $other = 0;
        $merged = 0;
        foreach ($rows as $row) {
            if ($row['count'] < $min) {
                $other += $row['count'];
                $merged++;
            } else {
                $out[] = $row;
            }
        }
        usort($out, fn ($a, $b) => $b['count'] <=> $a['count'] ?: strcmp($a['key'], $b['key']));
        if ($other > 0) {
            $out[] = ['key' => 'other', 'count' => $other, 'merged' => $merged];
        }

        return $out;
    }
}

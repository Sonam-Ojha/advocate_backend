<?php

namespace App\Services\Analytics;

use App\Enums\UsageFeature;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Feature usage (Phase 17, §20): events, user-days, distinct users, adoption (feature users / active users), trends, usage by
 * plan and engagement. Built from `feature_usage_daily` (counters) and `feature_usage_users` (per-day dedupe) only.
 */
final class FeatureAnalytics
{
    /**
     * @param  array{role?: ?string, plan?: ?string, feature?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function report(AnalyticsRange $range, array $filters): array
    {
        $role = $filters['role'] ?? null;
        $plan = $filters['plan'] ?? null;
        $scope = function (Builder $q) use ($range, $role, $plan): Builder {
            $q->whereBetween('date', [$range->fromDate(), $range->toDate()]);
            if ($role !== null) {
                $q->where('role', $role);
            } else {
                $q->whereIn('role', AnalyticsQueries::productRoles());
            }
            if ($plan !== null) {
                $q->where('plan_code', $plan === 'none' ? '' : $plan);
            }

            return $q;
        };

        $counters = $scope(DB::table('feature_usage_daily'))->selectRaw('feature, SUM(events) as events, SUM(users) as user_days')
            ->groupBy('feature')->get()->keyBy('feature');
        $distinct = $scope(DB::table('feature_usage_users'))->selectRaw('feature, COUNT(DISTINCT user_id) as users')
            ->groupBy('feature')->pluck('users', 'feature');
        $featureUsers = (int) $scope(DB::table('feature_usage_users'))->distinct()->count('user_id');
        // Distinct pairs through a subquery (no string concatenation: `||` is OR in MySQL).
        $pairs = DB::query()->fromSub($scope(DB::table('feature_usage_users'))->select(['feature', 'user_id'])->distinct(), 'p')->count();

        // Active users with the same role / current-plan filter (denominator of adoption).
        $activeQuery = DB::table('user_activity_days')->whereBetween('date', [$range->fromDate(), $range->toDate()])
            ->whereIn('user_id', AnalyticsQueries::users(['role' => $role, 'plan' => $plan === 'none' ? null : $plan]));
        $active = (int) (clone $activeQuery)->distinct()->count('user_id');
        $activeDays = DB::query()->fromSub((clone $activeQuery)->select(['user_id', 'date'])->distinct(), 'd')->count();

        $features = [];
        foreach (UsageFeature::cases() as $feature) {
            $row = $counters[$feature->value] ?? null;
            $users = (int) ($distinct[$feature->value] ?? 0);
            $events = (int) ($row->events ?? 0);
            $features[] = [
                'feature' => $feature->value,
                'label' => $feature->label(),
                'events' => $events,
                'user_days' => (int) ($row->user_days ?? 0),
                'users' => $users,
                'adoption_percent' => $active > 0 ? round($users * 100 / $active, 1) : null,
                'events_per_user' => $users > 0 ? round($events / $users, 1) : null,
            ];
        }
        $ranked = $features;
        usort($ranked, fn ($a, $b) => [$b['users'], $b['events']] <=> [$a['users'], $a['events']] ?: strcmp($a['feature'], $b['feature']));
        $leastRanked = array_reverse($ranked);

        // Trend: events per day (all features, or one feature when filtered).
        $trendQuery = $scope(DB::table('feature_usage_daily'));
        if (($filters['feature'] ?? null) !== null) {
            $trendQuery->where('feature', $filters['feature']);
        }
        $trend = $trendQuery->selectRaw('date, SUM(events) as events, SUM(users) as users')->groupBy('date')->get()
            ->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
        $byDay = array_map(fn (string $d) => [
            'date' => $d, 'events' => (int) ($trend[$d]->events ?? 0), 'users' => (int) ($trend[$d]->users ?? 0),
        ], $range->dates());

        return [
            'range' => $range->payload(),
            'filters' => ['role' => $role, 'plan' => $plan, 'feature' => $filters['feature'] ?? null],
            'label' => 'actual',
            'active_users' => $active,
            'features' => $features,
            'most_used' => array_slice(array_column($ranked, 'feature'), 0, 5),
            'least_used' => array_slice(array_column($leastRanked, 'feature'), 0, 5),
            'by_day' => $byDay,
            'by_plan' => $this->byPlan($scope),
            'engagement' => [
                'feature_users' => $featureUsers,
                'features_per_user' => $featureUsers > 0 ? round($pairs / $featureUsers, 2) : null,
                'active_days_per_active_user' => $active > 0 ? round($activeDays / $active, 2) : null,
                'events_per_active_user' => $active > 0 ? round(array_sum(array_column($features, 'events')) / $active, 1) : null,
            ],
            'tracking' => ['retention_days' => (int) config('legalworkspace.analytics.retention_days', 400)],
        ];
    }

    /**
     * Distinct users and events per plan (empty plan = none), plans with fewer users than the minimum merged into "other".
     *
     * @return list<array<string, mixed>>
     */
    private function byPlan(callable $scope): array
    {
        $rows = $scope(DB::table('feature_usage_users'))
            ->selectRaw('plan_code, COUNT(DISTINCT user_id) as users, SUM(events) as events')->groupBy('plan_code')->get();
        $min = AnalyticsQueries::minGroup();
        $out = [];
        $other = ['plan' => 'other', 'users' => 0, 'events' => 0];
        foreach ($rows as $row) {
            if ((int) $row->users < $min) {
                $other['users'] += (int) $row->users;
                $other['events'] += (int) $row->events;

                continue;
            }
            $out[] = ['plan' => $row->plan_code === '' ? null : (string) $row->plan_code, 'users' => (int) $row->users, 'events' => (int) $row->events];
        }
        usort($out, fn ($a, $b) => $b['users'] <=> $a['users']);
        if ($other['users'] > 0) {
            $out[] = $other;
        }

        return $out;
    }
}

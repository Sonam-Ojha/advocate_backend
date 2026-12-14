<?php

namespace App\Services\Analytics;

use App\Enums\AdvocateVerificationStatus;
use App\Enums\PlatformRole;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * User growth and engagement (Phase 17, §19; formulas in docs/BUSINESS_ANALYTICS.md). Aggregates only: counts per day, role,
 * state and cohort, never a name, contact or record. Breakdowns smaller than `analytics.min_group_size` are merged into
 * "other" (states) or suppressed (cohorts). District is not collected anywhere, so it is reported as unavailable.
 */
final class GrowthAnalytics
{
    /**
     * @param  array{role?: ?string, state?: ?string, plan?: ?string, verification?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function growth(AnalyticsRange $range, array $filters): array
    {
        $to = $range->toUtc();
        $roles = $filters['role'] ?? null ? [$filters['role']] : AnalyticsQueries::productRoles();

        // Totals as of the end of the range, per role.
        $registered = $this->byRole(AnalyticsQueries::users($filters)->where('users.created_at', '<=', $to), $roles);
        $new = $this->byRole(AnalyticsQueries::users($filters)->whereBetween('users.created_at', [$range->fromUtc(), $to]), $roles);
        $verified = in_array(PlatformRole::Advocate->value, $roles, true)
            ? AnalyticsQueries::users([...$filters, 'role' => PlatformRole::Advocate->value])->where('users.created_at', '<=', $to)
                ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('advocate_profiles')->whereColumn('advocate_profiles.user_id', 'users.id')
                    ->where('advocate_profiles.verification_status', AdvocateVerificationStatus::Verified->value))->count()
            : 0;

        // Registrations per day and role.
        $day = $range->localDate('users.created_at');
        $rows = $this->withRole(AnalyticsQueries::users($filters)->whereBetween('users.created_at', [$range->fromUtc(), $to]), $roles)
            ->selectRaw("{$day} as day, roles.name as role, COUNT(DISTINCT users.id) as total")
            ->groupByRaw("{$day}, roles.name")->get();
        $byDay = [];
        foreach ($range->dates() as $date) {
            $byDay[$date] = ['date' => $date, 'advocates' => 0, 'clients' => 0, 'total' => 0];
        }
        foreach ($rows as $row) {
            if (isset($byDay[$row->day])) {
                $key = $row->role === PlatformRole::Advocate->value ? 'advocates' : 'clients';
                $byDay[$row->day][$key] += (int) $row->total;
                $byDay[$row->day]['total'] += (int) $row->total;
            }
        }
        $byMonth = [];
        foreach ($byDay as $d) {
            $m = substr($d['date'], 0, 7);
            $byMonth[$m] ??= ['month' => $m, 'advocates' => 0, 'clients' => 0, 'total' => 0];
            foreach (['advocates', 'clients', 'total'] as $k) {
                $byMonth[$m][$k] += $d[$k];
            }
        }

        // The previous period of the same length, for the growth rate.
        $previousFrom = $range->from->subDays($range->days());
        $previous = AnalyticsQueries::users($filters)
            ->whereBetween('users.created_at', [$previousFrom->startOfDay()->utc(), $range->from->subDay()->endOfDay()->utc()])->count();
        $newTotal = array_sum($new);

        return [
            'range' => $range->payload(),
            'filters' => $this->filtersPayload($filters),
            'label' => 'actual',
            'totals' => [
                'registered' => array_sum($registered),
                'advocates' => $registered[PlatformRole::Advocate->value] ?? 0,
                'clients' => $registered[PlatformRole::Client->value] ?? 0,
                'verified_advocates' => $verified,
                'verification_as_of' => 'now',
                'new_registrations' => $newTotal,
                'new_advocates' => $new[PlatformRole::Advocate->value] ?? 0,
                'new_clients' => $new[PlatformRole::Client->value] ?? 0,
                'previous_period_registrations' => $previous,
                'growth_rate_percent' => $previous > 0 ? round(($newTotal - $previous) * 100 / $previous, 1) : null,
            ],
            'by_day' => array_values($byDay),
            'by_month' => array_values($byMonth),
            'conversion' => $this->conversion($range, $filters),
            'by_state' => $this->byState($range, $filters),
            'by_district' => ['status' => 'unavailable', 'reason' => 'not_collected', 'message' => __('analytics.district_unavailable')],
        ];
    }

    /**
     * Active users, DAU / WAU / MAU, returning users, weekly retention cohorts and onboarding completion.
     *
     * @param  array{role?: ?string, state?: ?string, plan?: ?string, verification?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function engagement(AnalyticsRange $range, array $filters): array
    {
        $users = fn () => AnalyticsQueries::users($filters);
        $activity = fn (string $from, string $to) => DB::table('user_activity_days')->whereBetween('date', [$from, $to])
            ->whereIn('user_id', $users());

        $toDate = $range->toDate();
        $dauSeries = $activity($range->fromDate(), $toDate)->selectRaw('date, COUNT(DISTINCT user_id) as users')
            ->groupBy('date')->pluck('users', 'date');
        $byDay = [];
        foreach ($range->dates() as $date) {
            $byDay[] = ['date' => $date, 'active_users' => (int) ($dauSeries[$date] ?? $dauSeries[$date.' 00:00:00'] ?? 0)];
        }
        $active = (int) $activity($range->fromDate(), $toDate)->distinct()->count('user_id');
        $dau = (int) $activity($toDate, $toDate)->distinct()->count('user_id');
        $wau = (int) $activity($range->to->subDays(6)->toDateString(), $toDate)->distinct()->count('user_id');
        $mau = (int) $activity($range->to->subDays(29)->toDateString(), $toDate)->distinct()->count('user_id');
        $averageDau = $range->days() > 0 ? round(array_sum(array_column($byDay, 'active_users')) / $range->days(), 1) : 0.0;

        $returning = (int) $activity($range->fromDate(), $toDate)
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('user_activity_days as earlier')
                ->whereColumn('earlier.user_id', 'user_activity_days.user_id')->where('earlier.date', '<', $range->fromDate()))
            ->distinct()->count('user_id');

        $byPlatform = $activity($range->fromDate(), $toDate)->selectRaw('platform, COUNT(DISTINCT user_id) as users')
            ->groupBy('platform')->pluck('users', 'platform')->map(fn ($v) => (int) $v)->all();

        return [
            'range' => $range->payload(),
            'filters' => $this->filtersPayload($filters),
            'label' => 'actual',
            'active_users' => $active,
            'dau' => $dau,
            'wau' => $wau,
            'mau' => $mau,
            'as_of' => $toDate,
            'average_dau' => $averageDau,
            'stickiness_percent' => $mau > 0 ? round($averageDau * 100 / $mau, 1) : null,
            'returning_users' => $returning,
            'new_active_users' => max(0, $active - $returning),
            'by_platform' => array_map(fn (string $p) => ['platform' => $p, 'active_users' => $byPlatform[$p] ?? 0], UsageTracking::PLATFORMS),
            'by_day' => $byDay,
            'retention' => $this->cohorts($range, $filters),
            'onboarding' => $this->onboarding($range, $filters),
            'tracking' => ['retention_days' => (int) config('legalworkspace.analytics.retention_days', 400)],
        ];
    }

    /**
     * @param  list<string>  $roles
     * @return array<string, int>
     */
    private function byRole(Builder $users, array $roles): array
    {
        return $this->withRole($users, $roles)->selectRaw('roles.name as role, COUNT(DISTINCT users.id) as total')
            ->groupBy('roles.name')->pluck('total', 'role')->map(fn ($v) => (int) $v)->all();
    }

    /** @param  list<string>  $roles */
    private function withRole(Builder $users, array $roles): Builder
    {
        // The caller adds its own aggregate columns.
        return $users->select([])->join('model_has_roles', function ($join) {
            $join->on('model_has_roles.model_id', '=', 'users.id')->where('model_has_roles.model_type', (new User)->getMorphClass());
        })->join('roles', 'roles.id', '=', 'model_has_roles.role_id')->whereIn('roles.name', $roles);
    }

    /**
     * Registered in the range → active on a later day (activation) and, for advocates, → a received payment through a real
     * gateway (paid conversion).
     *
     * @param  array<string, ?string>  $filters
     * @return array<string, mixed>
     */
    private function conversion(AnalyticsRange $range, array $filters): array
    {
        $registered = fn () => AnalyticsQueries::users($filters)->whereBetween('users.created_at', [$range->fromUtc(), $range->toUtc()]);
        $total = $registered()->count();
        $day = SqlDates::localDate('users.created_at', $range->timezone, $range->middle());
        $activated = $registered()->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('user_activity_days')
            ->whereColumn('user_activity_days.user_id', 'users.id')->whereRaw("user_activity_days.date > {$day}"))->count();

        $advocates = $registered();
        AnalyticsQueries::whereRole($advocates, [PlatformRole::Advocate->value]);
        $advocateTotal = (clone $advocates)->count();
        $paid = Schema::hasTable('payments') ? $advocates->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('payments')
            ->whereColumn('payments.user_id', 'users.id')->whereIn('payments.status', AnalyticsQueries::RECEIVED_PAYMENT_STATUSES)
            ->where('payments.amount_minor', '>', 0)->whereNotIn('payments.gateway', AnalyticsQueries::testGateways()))->count() : 0;

        return [
            'registered' => $total,
            'activated' => $activated,
            'activation_rate_percent' => $total > 0 ? round($activated * 100 / $total, 1) : null,
            'advocates_registered' => $advocateTotal,
            'advocates_paid' => $paid,
            'paid_conversion_rate_percent' => $advocateTotal > 0 ? round($paid * 100 / $advocateTotal, 1) : null,
        ];
    }

    /**
     * Advocates by the state of their network profile (registered up to the end of the range), small states merged.
     *
     * @param  array<string, ?string>  $filters
     * @return array<string, mixed>
     */
    private function byState(AnalyticsRange $range, array $filters): array
    {
        if (($filters['role'] ?? null) === PlatformRole::Client->value) {
            return ['status' => 'unavailable', 'reason' => 'advocates_only', 'items' => []];
        }
        $advocates = AnalyticsQueries::users([...$filters, 'role' => PlatformRole::Advocate->value])->where('users.created_at', '<=', $range->toUtc());
        $rows = DB::table('advocate_network_profiles')->whereIn('user_id', $advocates)->whereNotNull('state_key')->where('state_key', '<>', '')
            ->selectRaw('state_key, MIN(state) as state, COUNT(*) as total')->groupBy('state_key')->get();
        $newRows = DB::table('advocate_network_profiles')
            ->whereIn('user_id', AnalyticsQueries::users([...$filters, 'role' => PlatformRole::Advocate->value])
                ->whereBetween('users.created_at', [$range->fromUtc(), $range->toUtc()]))
            ->whereNotNull('state_key')->where('state_key', '<>', '')
            ->selectRaw('state_key, COUNT(*) as total')->groupBy('state_key')->pluck('total', 'state_key');
        $labels = [];
        $items = [];
        foreach ($rows as $row) {
            $labels[$row->state_key] = $row->state;
            $items[] = ['key' => (string) $row->state_key, 'count' => (int) $row->total];
        }
        $merged = AnalyticsQueries::mergeSmall($items);
        $withState = array_sum(array_column($items, 'count'));
        $all = (clone $advocates)->count();

        return [
            'status' => 'ready',
            'min_group_size' => AnalyticsQueries::minGroup(),
            'items' => array_map(fn (array $i) => [
                'state' => $i['key'] === 'other' ? null : ($labels[$i['key']] ?? $i['key']),
                'key' => $i['key'],
                'advocates' => $i['count'],
                'new_in_range' => $i['key'] === 'other' ? null : (int) ($newRows[$i['key']] ?? 0),
                'merged_groups' => $i['merged'] ?? null,
            ], $merged),
            'not_given' => max(0, $all - $withState),
        ];
    }

    /**
     * Weekly retention cohorts: users registered in each of the last N weeks (Monday start) up to the end of the range, and
     * the share of them active in each following week. Cohorts smaller than the minimum group size are suppressed.
     *
     * @param  array<string, ?string>  $filters
     * @return array<string, mixed>
     */
    private function cohorts(AnalyticsRange $range, array $filters): array
    {
        $weeks = max(1, min(26, (int) config('legalworkspace.analytics.cohort_weeks', 8)));
        $lastWeek = $range->to->startOfWeek(CarbonImmutable::MONDAY);
        $firstWeek = $lastWeek->subWeeks($weeks - 1);
        $tz = $range->timezone;

        $members = AnalyticsQueries::users($filters)
            ->whereBetween('users.created_at', [$firstWeek->startOfDay()->utc(), $range->toUtc()])
            ->select(['users.id', 'users.created_at'])->get();
        $cohortOf = [];
        $sizes = [];
        foreach ($members as $m) {
            $week = CarbonImmutable::parse($m->created_at, 'UTC')->setTimezone($tz)->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
            $cohortOf[(int) $m->id] = $week;
            $sizes[$week] = ($sizes[$week] ?? 0) + 1;
        }

        $retained = [];
        if ($cohortOf !== []) {
            $rows = DB::table('user_activity_days')->whereBetween('date', [$firstWeek->toDateString(), $range->toDate()])
                ->whereIn('user_id', AnalyticsQueries::users($filters)->whereBetween('users.created_at', [$firstWeek->startOfDay()->utc(), $range->toUtc()]))
                ->select(['user_id', 'date'])->distinct()->get();
            $seen = [];
            foreach ($rows as $row) {
                $uid = (int) $row->user_id;
                if (! isset($cohortOf[$uid])) {
                    continue;
                }
                $cohort = CarbonImmutable::parse($cohortOf[$uid], $tz);
                $activeWeek = CarbonImmutable::parse(substr((string) $row->date, 0, 10), $tz)->startOfWeek(CarbonImmutable::MONDAY);
                $offset = (int) round($cohort->diffInDays($activeWeek) / 7);
                if ($offset < 0 || isset($seen[$uid][$offset])) {
                    continue;
                }
                $seen[$uid][$offset] = true;
                $retained[$cohortOf[$uid]][$offset] = ($retained[$cohortOf[$uid]][$offset] ?? 0) + 1;
            }
        }

        $min = AnalyticsQueries::minGroup();
        $cohorts = [];
        for ($w = $firstWeek; $w->lte($lastWeek); $w = $w->addWeek()) {
            $key = $w->toDateString();
            $size = $sizes[$key] ?? 0;
            $available = (int) round($w->diffInDays($lastWeek) / 7) + 1;
            $suppressed = $size > 0 && $size < $min;
            $points = [];
            for ($k = 0; $k < $available; $k++) {
                $count = $retained[$key][$k] ?? 0;
                $points[] = [
                    'week' => $k,
                    'active_users' => $suppressed ? null : $count,
                    'percent' => $suppressed || $size === 0 ? null : round($count * 100 / $size, 1),
                ];
            }
            $cohorts[] = ['week_start' => $key, 'users' => $suppressed ? null : $size, 'suppressed' => $suppressed, 'weeks' => $points];
        }

        return ['period' => 'week', 'week_starts_on' => 'monday', 'min_group_size' => $min, 'cohorts' => $cohorts];
    }

    /**
     * Onboarding state of the users registered in the range (from user_preferences; no row = not started).
     *
     * @param  array<string, ?string>  $filters
     * @return array<string, mixed>
     */
    private function onboarding(AnalyticsRange $range, array $filters): array
    {
        $users = AnalyticsQueries::users($filters)->whereBetween('users.created_at', [$range->fromUtc(), $range->toUtc()]);
        $total = (clone $users)->count();
        $completed = 0;
        $dismissed = 0;
        foreach (DB::table('user_preferences')->whereIn('user_id', $users)->whereNotNull('onboarding')->select(['id', 'onboarding'])->lazyById(500) as $row) {
            $state = json_decode((string) $row->onboarding, true);
            if (! is_array($state)) {
                continue;
            }
            if (! empty($state['completed_at'])) {
                $completed++;
            } elseif (! empty($state['dismissed_at'])) {
                $dismissed++;
            }
        }

        return [
            'registered' => $total,
            'completed' => $completed,
            'dismissed' => $dismissed,
            'completion_rate_percent' => $total > 0 ? round($completed * 100 / $total, 1) : null,
        ];
    }

    /**
     * @param  array<string, ?string>  $filters
     * @return array<string, ?string>
     */
    private function filtersPayload(array $filters): array
    {
        return [
            'role' => $filters['role'] ?? null,
            'state' => $filters['state'] ?? null,
            'district' => null,
            'plan' => $filters['plan'] ?? null,
            'verification' => $filters['verification'] ?? null,
        ];
    }
}

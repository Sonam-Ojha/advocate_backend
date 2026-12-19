<?php

namespace App\Services\Admin;

use App\Enums\AuthEventType;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Super Admin dashboard (Phase 16): platform figures for a date range, counted from the real tables. Counts and
 * account-level data only — never a case, document, message or client detail. Each section appears only when the admin's
 * role may view its module (`dashboard.view` opens the page; `advocates.view` the people figures, and so on).
 *
 * Dates are platform-timezone calendar days (`legalworkspace.admin.timezone`); timestamps are stored in UTC.
 */
class AdminDashboard
{
    public const MAX_DAYS = 366;

    public function __construct(private readonly AdminAccess $access) {}

    /** @return array<string, mixed> */
    public function build(User $admin, ?string $from, ?string $to): array
    {
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');
        $end = $to !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $to, $tz) : CarbonImmutable::now($tz)->startOfDay();
        $start = $from !== null ? CarbonImmutable::createFromFormat('!Y-m-d', $from, $tz) : $end->subDays(29);
        if ($start->diffInDays($end) >= self::MAX_DAYS) {
            $start = $end->subDays(self::MAX_DAYS - 1);
        }
        // UTC bounds: [start 00:00, end + 1 day 00:00) in the platform timezone.
        $range = [$start->utc(), $end->addDay()->utc()];
        $days = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }
        $can = fn (string $permission) => $this->access->can($admin, $permission);

        $sections = [];
        if ($can('advocates.view') || $can('clients.view')) {
            $sections['people'] = $this->people($range, $days, $tz, $can('advocates.view'), $can('clients.view'));
        }
        if ($can('advocates.view')) {
            $sections['locations'] = $this->locations();
            $sections['usage'] = $this->usage($range, $days, $tz);
        }
        if ($can('verification.view')) {
            $sections['verification'] = [
                'submitted' => DB::table('advocate_verification_requests')->where('status', 'submitted')->count(),
                'needs_info' => DB::table('advocate_verification_requests')->where('status', 'needs_info')->count(),
                'approved_in_range' => DB::table('advocate_verification_requests')->where('status', 'approved')->whereBetween('updated_at', $range)->count(),
            ];
        }
        if ($can('support.view')) {
            $sections['support'] = [
                'open' => DB::table('support_tickets')->whereIn('status', ['open', 'assigned', 'in_progress'])->count(),
                'waiting_for_user' => DB::table('support_tickets')->where('status', 'waiting_for_user')->count(),
                'created_in_range' => DB::table('support_tickets')->whereBetween('created_at', $range)->count(),
            ];
        }
        if ($can('billing.view')) {
            $sections['billing'] = $this->billing($range, $days, $tz);
        }
        if ($can('ai.view')) {
            $ai = DB::table('ai_requests')->whereBetween('created_at', $range);
            $sections['ai'] = [
                'requests' => (clone $ai)->count(),
                'failed' => (clone $ai)->whereNotNull('error_code')->count(),
                'tokens' => (int) (clone $ai)->sum('total_tokens'),
                'users' => (clone $ai)->distinct()->count('user_id'),
                // Estimated provider cost in USD (AiCost); null rows (no price configured) count as 0.
                'cost_usd' => round((float) (clone $ai)->sum('cost'), 4),
                'series' => [
                    'requests' => $this->perDay(DB::table('ai_requests'), 'created_at', $range, $days, $tz),
                    'cost_usd' => $this->perDay(DB::table('ai_requests'), 'created_at', $range, $days, $tz, sum: 'cost'),
                ],
            ];
        }

        return [
            'range' => ['from' => $start->toDateString(), 'to' => $end->toDateString(), 'timezone' => $tz],
            'generated_at' => now()->toIso8601String(),
            'sections' => $sections,
        ];
    }

    /** @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range */
    private function people(array $range, array $days, string $tz, bool $advocates, bool $clients): array
    {
        $roles = array_values(array_filter([$advocates ? PlatformRole::Advocate->value : null, $clients ? PlatformRole::Client->value : null]));
        $result = [];
        $series = [];
        foreach ($roles as $role) {
            $byStatus = $this->withRole($role)->selectRaw('users.status as status, count(*) as total')->groupBy('users.status')->pluck('total', 'status');
            $result[$role] = [
                'total' => (int) $byStatus->sum(),
                'active' => (int) ($byStatus[UserStatus::Active->value] ?? 0),
                'suspended' => (int) ($byStatus[UserStatus::Suspended->value] ?? 0),
                'deactivated' => (int) ($byStatus[UserStatus::Deactivated->value] ?? 0),
                'new_in_range' => $this->withRole($role)->whereBetween('users.created_at', $range)->count(),
                'signed_in_in_range' => $this->withRole($role)->whereBetween('users.last_login_at', $range)->count(),
            ];
            $series[$role] = $this->perDay($this->withRole($role), 'users.created_at', $range, $days, $tz);
        }
        if ($advocates) {
            $result['advocate']['verified'] = DB::table('advocate_profiles')->where('verification_status', 'verified')->count();
        }

        // People who signed in each day (each person once a day).
        $signIns = DB::table('auth_events')->where('type', AuthEventType::LoginSucceeded->value)->whereNotNull('user_id');

        return [...$result, 'registrations' => $series, 'sign_ins' => $this->perDay($signIns, 'occurred_at', $range, $days, $tz, distinct: 'user_id')];
    }

    /** Advocates by state and city, from the location they gave in their network profile (district is not collected). */
    private function locations(): array
    {
        $base = fn () => DB::table('advocate_network_profiles')->join('users', 'users.id', '=', 'advocate_network_profiles.user_id')
            ->where('users.status', UserStatus::Active->value);
        $top = fn (string $column) => $base()->whereNotNull("advocate_network_profiles.$column")->where("advocate_network_profiles.$column", '<>', '')
            ->selectRaw("advocate_network_profiles.$column as name, count(*) as total")->groupBy("advocate_network_profiles.$column")
            ->orderByDesc('total')->orderBy('name')->limit(10)->get()
            ->map(fn ($row) => ['name' => (string) $row->name, 'count' => (int) $row->total])->values();

        return [
            'with_location' => $base()->where(fn (Builder $q) => $q->whereNotNull('advocate_network_profiles.state')->orWhereNotNull('advocate_network_profiles.city'))->count(),
            'states' => $top('state'),
            'cities' => $top('city'),
        ];
    }

    /** Cases, hearings and tasks created per day across all practices (counts only). */
    private function usage(array $range, array $days, string $tz): array
    {
        $result = [];
        foreach (['cases', 'hearings', 'tasks'] as $table) {
            $series = $this->perDay(DB::table($table), 'created_at', $range, $days, $tz);
            $result[$table] = ['in_range' => (int) array_sum(array_column($series, 'value')), 'series' => $series];
        }

        return $result;
    }

    /** @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range */
    private function billing(array $range, array $days, string $tz): array
    {
        $now = now();
        $current = fn (string $status) => DB::table('subscriptions')->where('status', $status)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->count();
        $paid = DB::table('payments')->where('status', 'paid')->whereBetween('paid_at', $range);

        return [
            'active' => $current('active'),
            'trial' => $current('trial'),
            'complimentary' => DB::table('complimentary_accesses')->whereNull('revoked_at')
                ->where('starts_at', '<=', $now)->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))->count(),
            'payments_in_range' => (clone $paid)->count(),
            'revenue_minor_in_range' => (int) (clone $paid)->sum('amount_minor'),
            'failed_payments_in_range' => DB::table('payments')->where('status', 'failed')->whereBetween('created_at', $range)->count(),
            'revenue' => $this->perDay(DB::table('payments')->where('status', 'paid'), 'paid_at', $range, $days, $tz, sum: 'amount_minor'),
            // Subscribers per plan now (trial, active and grace periods that have not ended).
            'plans' => DB::table('subscriptions')->join('subscription_plans', 'subscription_plans.id', '=', 'subscriptions.subscription_plan_id')
                ->whereIn('subscriptions.status', ['trial', 'active', 'grace'])
                ->where(fn (Builder $q) => $q->whereNull('subscriptions.ends_at')->orWhere('subscriptions.ends_at', '>', $now))
                ->selectRaw('subscription_plans.name as name, count(*) as total')->groupBy('subscription_plans.name')->orderByDesc('total')->get()
                ->map(fn ($row) => ['name' => (string) $row->name, 'count' => (int) $row->total])->values(),
        ];
    }

    /**
     * One value per platform-timezone day of `$days`: the number of rows, the sum of `$sum`, or the number of different
     * `$distinct` values. Bucketed in PHP so the day follows the platform timezone on SQLite and MySQL alike.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range
     * @param  list<string>  $days
     * @return list<array{date: string, value: int|float}>
     */
    private function perDay(Builder $query, string $column, array $range, array $days, string $tz, ?string $sum = null, ?string $distinct = null): array
    {
        $values = array_fill_keys($days, 0);
        $seen = [];
        $select = array_filter(["$column as at", $sum ? "$sum as amount" : null, $distinct ? "$distinct as who" : null]);
        foreach ($query->whereBetween($column, $range)->select($select)->cursor() as $row) {
            $key = CarbonImmutable::parse($row->at, 'UTC')->setTimezone($tz)->toDateString();
            if (! isset($values[$key]) || ($distinct && isset($seen[$key][$row->who]))) {
                continue;
            }
            if ($distinct) {
                $seen[$key][$row->who] = true;
            }
            $values[$key] += $sum ? (float) $row->amount : 1;
        }

        return array_map(fn (string $date) => ['date' => $date, 'value' => is_float($values[$date]) ? round($values[$date], 4) : $values[$date]], $days);
    }

    private function withRole(string $role): Builder
    {
        return DB::table('users')
            ->join('model_has_roles', fn ($join) => $join->on('model_has_roles.model_id', '=', 'users.id')->where('model_has_roles.model_type', (new User)->getMorphClass()))
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', $role);
    }
}

<?php

namespace App\Services\Admin;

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
        $can = fn (string $permission) => $this->access->can($admin, $permission);

        $sections = [];
        if ($can('advocates.view') || $can('clients.view')) {
            $sections['people'] = $this->people($range, $start, $end, $tz, $can('advocates.view'), $can('clients.view'));
        }
        if ($can('advocates.view')) {
            $sections['locations'] = $this->locations();
        }
        if ($can('verification.view')) {
            $sections['verification'] = [
                'submitted' => DB::table('advocate_verification_requests')->where('status', 'submitted')->count(),
                'needs_info' => DB::table('advocate_verification_requests')->where('status', 'needs_info')->count(),
                'approved_in_range' => DB::table('advocate_verification_requests')->where('status', 'approved')->whereBetween('updated_at', $range)->count(),
            ];
        }
        if ($can('advocates.edit') || $can('clients.edit')) {
            $sections['deletion'] = ['pending' => DB::table('account_deletion_requests')->where('status', 'pending')->count()];
        }
        if ($can('support.view')) {
            $sections['support'] = [
                'open' => DB::table('support_tickets')->whereIn('status', ['open', 'assigned', 'in_progress'])->count(),
                'waiting_for_user' => DB::table('support_tickets')->where('status', 'waiting_for_user')->count(),
                'created_in_range' => DB::table('support_tickets')->whereBetween('created_at', $range)->count(),
            ];
        }
        if ($can('feedback.view')) {
            $sections['feedback'] = [
                'new' => DB::table('feedback_items')->where('status', 'new')->count(),
                'created_in_range' => DB::table('feedback_items')->whereBetween('created_at', $range)->count(),
            ];
        }
        if ($can('moderation.view')) {
            $sections['moderation'] = [
                'open_reports' => DB::table('content_reports')->where('status', 'open')->count(),
                'reports_in_range' => DB::table('content_reports')->whereBetween('created_at', $range)->count(),
            ];
        }
        if ($can('billing.view')) {
            $sections['billing'] = $this->billing($range);
        }
        if ($can('ai.view')) {
            $ai = DB::table('ai_requests')->whereBetween('created_at', $range);
            $sections['ai'] = [
                'requests' => (clone $ai)->count(),
                'failed' => (clone $ai)->whereNotNull('error_code')->count(),
                'tokens' => (int) (clone $ai)->sum('total_tokens'),
                'users' => (clone $ai)->distinct()->count('user_id'),
            ];
        }

        return [
            'range' => ['from' => $start->toDateString(), 'to' => $end->toDateString(), 'timezone' => $tz],
            'generated_at' => now()->toIso8601String(),
            'sections' => $sections,
        ];
    }

    /** @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range */
    private function people(array $range, CarbonImmutable $start, CarbonImmutable $end, string $tz, bool $advocates, bool $clients): array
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
            // New accounts per day (bucketed in PHP so the day follows the platform timezone on SQLite and MySQL alike).
            $days = [];
            for ($day = $start; $day->lte($end); $day = $day->addDay()) {
                $days[$day->toDateString()] = 0;
            }
            $this->withRole($role)->whereBetween('users.created_at', $range)->orderBy('users.id')->select('users.created_at')
                ->chunk(1000, function ($rows) use (&$days, $tz) {
                    foreach ($rows as $row) {
                        $key = CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone($tz)->toDateString();
                        if (isset($days[$key])) {
                            $days[$key]++;
                        }
                    }
                });
            $series[$role] = collect($days)->map(fn (int $count, string $date) => ['date' => $date, 'count' => $count])->values();
        }
        if ($advocates) {
            $result['advocate']['verified'] = DB::table('advocate_profiles')->where('verification_status', 'verified')->count();
        }

        return [...$result, 'registrations' => $series];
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

    /** @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $range */
    private function billing(array $range): array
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
        ];
    }

    private function withRole(string $role): Builder
    {
        return DB::table('users')
            ->join('model_has_roles', fn ($join) => $join->on('model_has_roles.model_id', '=', 'users.id')->where('model_has_roles.model_type', (new User)->getMorphClass()))
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', $role);
    }
}

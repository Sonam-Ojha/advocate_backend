<?php

namespace App\Services\People;

use App\Enums\AdminStatus;
use App\Enums\MembershipStatus;
use App\Enums\OrganizationType;
use App\Enums\PlatformRole;
use App\Enums\ReportStatus;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Billing\SubscriberDirectory;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Advocate and client lists for the Super Admin (Phase 16, group A): search, filters and the per-row figures, without N+1
 * (eager loads, withCount / withExists, one query per access status for a whole page). Account-level data and counts only
 * (D7): never client names of a practice, case data or documents.
 */
class PeopleDirectory
{
    public function __construct(private readonly SubscriberDirectory $subscribers) {}

    /** @return array<string, mixed> */
    public static function advocateFilterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'verification' => ['nullable', Rule::in(['unverified', 'pending', 'verified'])],
            'access' => ['nullable', Rule::in(SubscriberDirectory::STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in(['name', 'joined', 'last_sign_in'])],
        ];
    }

    /** @return array<string, mixed> */
    public static function clientFilterRules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'reported' => ['nullable', 'boolean'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in(['name', 'joined', 'last_sign_in'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    public function advocates(array $filters): Builder
    {
        $query = filled($filters['access'] ?? null)
            ? $this->subscribers->withStatus((string) $filters['access'])
            : User::query()->role(PlatformRole::Advocate->value);
        $search = trim((string) ($filters['search'] ?? ''));

        $query->with(['advocateProfile', 'advocateStatistic'])
            ->withExists(['platformAdmin as has_admin_access' => fn (Builder $q) => $q->where('status', AdminStatus::Active->value)])
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search) {
                $this->searchAccount($w, $search);
                $w->orWhereHas('advocateProfile', fn (Builder $p) => Like::any($p, ['enrollment_number'], $search));
            }))
            ->when($filters['verification'] ?? null, function (Builder $q, string $status) {
                // Advocates without a profile row count as unverified.
                $status === 'unverified'
                    ? $q->where(fn (Builder $w) => $w->whereDoesntHave('advocateProfile')
                        ->orWhereHas('advocateProfile', fn (Builder $p) => $p->where('verification_status', 'unverified')))
                    : $q->whereHas('advocateProfile', fn (Builder $p) => $p->where('verification_status', $status));
            });

        return $this->common($query, $filters);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    public function clients(array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $reported = fn (QueryBuilder $q) => $q->selectRaw('1')->from('content_reports')
            ->whereColumn('content_reports.subject_user_id', 'users.id')->where('content_reports.status', ReportStatus::Open->value);

        $query = User::query()->role(PlatformRole::Client->value)->select('users.*')
            ->selectSub(fn (QueryBuilder $q) => $q->selectRaw('COUNT(DISTINCT clients.advocate_id)')->from('clients')
                ->whereColumn('clients.user_id', 'users.id'), 'linked_advocates')
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $this->searchAccount($w, $search)))
            ->when(array_key_exists('reported', $filters) && $filters['reported'] !== null, fn (Builder $q) => filter_var($filters['reported'], FILTER_VALIDATE_BOOLEAN)
                ? $q->whereExists($reported) : $q->whereNotExists($reported));
        // Open reports about the person: a correlated count (content_reports has no Eloquent relation on User).
        $query->selectSub(fn (QueryBuilder $q) => $q->selectRaw('COUNT(*)')->from('content_reports')
            ->whereColumn('content_reports.subject_user_id', 'users.id')->where('content_reports.status', ReportStatus::Open->value), 'open_reports');

        return $this->common($query, $filters);
    }

    /**
     * Access status (SubscriberDirectory) for a set of advocates: one query per status, whatever the number of rows.
     *
     * @param  Collection<int, User>  $users
     * @return array<int, string> user id => status
     */
    public function accessStatuses(Collection $users): array
    {
        $ids = $users->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $now = CarbonImmutable::now();
        $map = [];
        foreach (SubscriberDirectory::STATUSES as $status) {
            foreach ($this->subscribers->withStatus($status, $now)->whereIn('users.id', $ids)->pluck('users.id') as $id) {
                $map[(int) $id] ??= $status;
            }
        }

        return $map;
    }

    /**
     * Counts for the advocate detail page (numbers only).
     *
     * @return array<string, int|null>
     */
    public function advocateCounts(User $user): array
    {
        $stats = $user->advocateStatistic;

        return [
            'cases' => $stats?->cases_total,
            'cases_active' => $stats?->cases_active,
            'cases_closed' => $stats?->cases_closed,
            'cases_archived' => $stats?->cases_archived,
            'clients' => $stats?->clients_total,
            'clients_with_portal' => $stats?->clients_with_portal,
            'documents' => DB::table('documents')->where('uploaded_by', $user->id)->count(),
            'chambers' => DB::table('organization_user')
                ->join('organizations', 'organizations.id', '=', 'organization_user.organization_id')
                ->where('organization_user.user_id', $user->id)
                ->where('organization_user.status', MembershipStatus::Active->value)
                ->where('organizations.type', OrganizationType::Chamber->value)
                ->count(),
        ];
    }

    /** @param Builder<User> $w */
    private function searchAccount(Builder $w, string $search): void
    {
        Like::any($w, ['users.name', 'users.email'], $search);
        $digits = (string) preg_replace('/\D/', '', $search);
        if (strlen($digits) >= 3) {
            $w->orWhere('users.phone', 'like', '%'.$digits.'%');
        }
    }

    /**
     * @param  Builder<User>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<User>
     */
    private function common(Builder $query, array $filters): Builder
    {
        $tz = (string) config('legalworkspace.admin.timezone', 'Asia/Kolkata');

        $query->when($filters['status'] ?? null, fn (Builder $q, $status) => $q->where('users.status', $status))
            ->when($filters['from'] ?? null, fn (Builder $q, $v) => $q->where('users.created_at', '>=', Carbon::parse($v, $tz)->startOfDay()->utc()))
            ->when($filters['to'] ?? null, fn (Builder $q, $v) => $q->where('users.created_at', '<=', Carbon::parse($v, $tz)->endOfDay()->utc()));

        match ($filters['sort'] ?? 'joined') {
            'name' => $query->orderBy('users.name'),
            'last_sign_in' => $query->orderByRaw('CASE WHEN users.last_login_at IS NULL THEN 1 ELSE 0 END')->orderByDesc('users.last_login_at'),
            default => $query->orderByDesc('users.created_at'),
        };

        return $query->orderBy('users.id');
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Admin\People;

use App\Enums\PlatformRole;
use App\Enums\RestrictionKind;
use App\Models\AdvocateVerificationRequest;
use App\Models\User;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\SubscriptionAccess;
use App\Services\People\PeopleDirectory;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Advocate management (Phase 16, group A; SUPER_ADMIN_REQUIREMENTS §5): list with search and filters, detail (account,
 * verification, subscription summary, counts only, sign-in history, notes, audit, moderation figures), suspend / restore /
 * restrict / sign out everywhere, notes, bulk actions and CSV export. Never practice data (D7).
 */
class AdvocateAdminController extends PeopleAdminController
{
    protected function role(): PlatformRole
    {
        return PlatformRole::Advocate;
    }

    protected function module(): string
    {
        return 'advocates';
    }

    protected function filterRules(): array
    {
        return PeopleDirectory::advocateFilterRules();
    }

    protected function query(array $filters): Builder
    {
        return $this->directory->advocates($filters);
    }

    /** GET /api/v1/admin/advocates — search (name, email, phone, enrollment number), status, verification, access, joined dates; plus the count per verification state. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate($this->filterRules());
        $page = $this->query($filters)->paginate(Paginated::perPage($request));
        $access = $this->directory->accessStatuses(collect($page->items()));

        return ApiResponse::success([
            ...Paginated::make($page, fn (User $u) => $this->payloads->advocateRow($u, $access[$u->id] ?? null)),
            'verification_counts' => $this->verificationCounts($filters),
        ]);
    }

    /**
     * Advocates per verification state under the other filters (the counts of the list's verification tabs).
     *
     * @param  array<string, mixed>  $filters
     * @return array{all: int, unverified: int, pending: int, verified: int}
     */
    private function verificationCounts(array $filters): array
    {
        $count = fn (?string $state): int => $this->query([...$filters, 'verification' => $state])->count();

        return ['all' => $count(null), 'unverified' => $count('unverified'), 'pending' => $count('pending'), 'verified' => $count('verified')];
    }

    /** GET /api/v1/admin/advocates/{user} */
    public function show(string $user, SubscriptionAccess $subscriptions, BillingPresenter $billing): JsonResponse
    {
        $advocate = $this->accounts->find($user, PlatformRole::Advocate);
        $advocate->load(['advocateProfile', 'advocateStatistic']);
        $state = $subscriptions->for($advocate, false);
        $requests = AdvocateVerificationRequest::query()->withCount('documents')->with('decider')
            ->where('user_id', $advocate->id)->orderByDesc('id')->limit(20)->get();
        $this->recordViewed($advocate);

        return ApiResponse::success([
            ...$this->detailCommon($advocate),
            'profile' => [
                'enrollment_number' => $advocate->advocateProfile?->enrollment_number,
                'bar_council' => $advocate->advocateProfile?->bar_council,
                'verification_status' => $advocate->advocateProfile?->verification_status?->value ?? 'unverified',
            ],
            'verification' => [
                'method' => 'manual',
                'status' => $advocate->advocateProfile?->verification_status?->value ?? 'unverified',
                'requests' => $requests->map(fn (AdvocateVerificationRequest $r) => [
                    ...$this->payloads->verificationRequest($r, documentsLoaded: false),
                    'documents_count' => (int) $r->documents_count,
                    'decided_by' => $r->decider === null ? null : ['uuid' => $r->decider->uuid, 'name' => $r->decider->name],
                ])->values(),
            ],
            'subscription' => [
                'access' => $state?->toArray(),
                'subscription' => $billing->subscription($state?->subscription),
            ],
            'counts' => [...$this->directory->advocateCounts($advocate), 'statistics_refreshed_at' => $advocate->advocateStatistic?->refreshed_at?->toIso8601String()],
        ]);
    }

    /** POST /api/v1/admin/advocates/{user}/restrict {kind: community|messaging, days, reason} — a Phase 14 restriction. */
    public function restrict(Request $request, string $user): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in([RestrictionKind::Community->value, RestrictionKind::Messaging->value])],
            'days' => ['required', 'integer', 'min:1', 'max:365'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);
        $target = $this->accounts->find($user, PlatformRole::Advocate);
        $restriction = $this->accounts->restrict($target, RestrictionKind::from($data['kind']), (int) $data['days'], trim($data['reason']), $request->user(), 'advocates');

        return ApiResponse::success([
            'uuid' => $restriction->uuid,
            'kind' => $restriction->kind->value,
            'ends_at' => $restriction->ends_at?->toIso8601String(),
        ], __('admin_people.messages.restricted'), 201);
    }

    protected function exportHeader(): array
    {
        return ['uuid', 'name', 'email', 'phone', 'status', 'verification_status', 'enrollment_number', 'bar_council',
            'access_status', 'cases', 'clients', 'has_admin_access', 'last_login_at', 'joined_at'];
    }

    protected function exportRows(iterable $users): iterable
    {
        $users = collect($users);
        $access = $this->directory->accessStatuses($users);
        foreach ($users as $u) {
            $row = $this->payloads->advocateRow($u, $access[$u->id] ?? null);
            yield [$row['uuid'], $row['name'], $row['email'], $row['phone'], $row['status'], $row['verification_status'],
                $row['enrollment_number'], $row['bar_council'], $row['access_status'], $row['cases'], $row['clients'],
                $row['has_admin_access'], $row['last_login_at'], $row['created_at']];
        }
    }
}

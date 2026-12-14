<?php

namespace App\Services\Practice;

use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\OrganizationStatus;
use App\Enums\OrganizationType;
use App\Models\Client;
use App\Models\LegalCase;
use App\Models\Organization;
use App\Models\User;
use App\Services\Chambers\ChamberPermissions;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Advocate-side data permissions for clients and cases.
 *
 * Every practice query starts here, so a record is only ever reachable
 * through one practice the advocate is an active member of:
 *   - the practice is the one named by the request's X-Practice header
 *     (Phase 08), or the advocate's default practice (their independent
 *     practice, else the first one they joined);
 *   - organization_id must be that practice, and
 *   - without "practice.view_all" the advocate sees only records assigned to
 *     them: cases they are responsible for or on the team of, clients they are
 *     responsible for or who are on such a case.
 * Records outside that scope are reported as 404 (their existence is not
 * revealed). Missing permissions are 403 permission_denied. Clients use
 * ClientPortalAccess instead.
 */
class PracticeAccess
{
    public const HEADER = 'X-Practice';

    /**
     * Resolved contexts per request object (controllers and their services
     * are reused across requests by the router, in tests and long-running
     * workers, so the memo must never outlive the request).
     *
     * @var \WeakMap<object, array<string, PracticeContext|null>>
     */
    private \WeakMap $resolved;

    public function __construct(private readonly ChamberPermissions $permissions)
    {
        $this->resolved = new \WeakMap;
    }

    /** The practice this request works in; 403 when the advocate has none or may not use it. */
    public function context(User $user): PracticeContext
    {
        $context = $this->contextOrNull($user);
        if ($context === null) {
            ApiAbort::with(__('practice.no_practice'), 'no_practice', 403);
        }

        return $context;
    }

    /** context() plus a permission check (403 permission_denied), for write endpoints. */
    public function contextWith(User $user, ChamberPermission $permission): PracticeContext
    {
        $context = $this->context($user);
        $this->authorize($context, $permission);

        return $context;
    }

    /**
     * The practice named by the X-Practice header, or the default practice;
     * null when the advocate has no practice at all. A header naming a
     * practice the advocate cannot use is refused (403 practice_unavailable).
     * Memoized per user and header for the request.
     */
    public function contextOrNull(User $user): ?PracticeContext
    {
        $requested = $this->requestedPractice();
        $request = request();
        $key = $user->id.':'.($requested ?? '');
        $memo = $this->resolved[$request] ?? [];
        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }

        if ($requested !== null) {
            $organization = $this->activeMemberships($user)->where('organizations.uuid', $requested)->first();
            if ($organization === null) {
                ApiAbort::with(__('chambers.practice_unavailable'), 'practice_unavailable', 403);
            }
        } else {
            $organization = $this->defaultPractice($user);
        }

        $memo[$key] = $organization === null ? null : $this->contextFor($user, $organization);
        $this->resolved[$request] = $memo;

        return $memo[$key];
    }

    /**
     * Context for a chamber named in the URL (chamber endpoints); 404 unless
     * the user is an active member.
     */
    public function chamberContext(User $user, string $uuid): PracticeContext
    {
        $organization = $this->activeMemberships($user)
            ->where('organizations.uuid', $uuid)
            ->where('organizations.type', OrganizationType::Chamber->value)
            ->first();
        if ($organization === null) {
            ApiAbort::with(__('chambers.not_found'), 'not_found', 404);
        }

        return $this->contextFor($user, $organization);
    }

    /** Builds the context from a loaded membership (pivot present). */
    public function contextFor(User $user, Organization $organization): PracticeContext
    {
        $role = MembershipRole::tryFrom((string) $organization->pivot?->role) ?? MembershipRole::Staff;

        return new PracticeContext(
            $user,
            $organization,
            $role,
            $this->permissions->effective($organization, $role, $organization->pivot?->permissions),
        );
    }

    /**
     * The practices the user can work in (active membership, practice active),
     * pivot loaded.
     *
     * @return BelongsToMany<Organization, User>
     */
    public function activeMemberships(User $user)
    {
        return $user->organizations()
            ->wherePivot('status', MembershipStatus::Active->value)
            ->where('organizations.status', OrganizationStatus::Active->value);
    }

    /** Independent practice first, else the first practice joined. */
    public function defaultPractice(User $user): ?Organization
    {
        return $this->activeMemberships($user)
            ->orderByRaw('CASE WHEN organizations.type = ? AND organizations.owner_id = ? THEN 0 ELSE 1 END', [OrganizationType::IndividualPractice->value, $user->id])
            ->orderByPivot('joined_at')
            ->orderBy('organizations.id')
            ->first();
    }

    /** 403 permission_denied unless the member holds the permission. */
    public function authorize(PracticeContext $context, ChamberPermission $permission): void
    {
        if (! $context->can($permission)) {
            throw new HttpResponseException(ApiResponse::error(
                __('chambers.permission_denied'), 'permission_denied', 403, meta: ['permission' => $permission->value],
            ));
        }
    }

    /** Whether the user is an active member of the context's practice (assignment targets). */
    public function activeMember(PracticeContext $context, string $userUuid): ?User
    {
        return $context->organization->activeMembers()->where('users.uuid', $userUuid)->first();
    }

    /** "Today" in the practice's timezone (hearing dates are calendar dates). */
    public function today(PracticeContext $context): string
    {
        return now($context->organization->timezone ?: (string) config('legalworkspace.practice.default_timezone'))->toDateString();
    }

    /** @return Builder<Client> */
    public function clients(PracticeContext $context): Builder
    {
        return Client::query()
            ->where('clients.organization_id', $context->organization->id)
            ->when(! $context->seesWholePractice(), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('clients.advocate_id', $context->user->id)
                ->orWhereIn('clients.id', fn ($sub) => $sub->select('case_client.client_id')
                    ->from('case_client')
                    ->whereIn('case_client.case_id', $this->assignedCaseIds($context)))));
    }

    /** @return Builder<LegalCase> */
    public function cases(PracticeContext $context): Builder
    {
        return LegalCase::query()
            ->where('cases.organization_id', $context->organization->id)
            ->when(! $context->seesWholePractice(), fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('cases.advocate_id', $context->user->id)
                ->orWhereIn('cases.id', fn ($sub) => $sub->select('case_members.case_id')
                    ->from('case_members')
                    ->where('case_members.user_id', $context->user->id))));
    }

    public function findClient(PracticeContext $context, string $uuid): Client
    {
        return $this->clients($context)->where('clients.uuid', $uuid)->firstOrFail();
    }

    public function findCase(PracticeContext $context, string $uuid): LegalCase
    {
        return $this->cases($context)->where('cases.uuid', $uuid)->firstOrFail();
    }

    /** Subquery: ids of the cases assigned to the member in this practice. */
    private function assignedCaseIds(PracticeContext $context): \Closure
    {
        return fn ($q) => $q->select('cases.id')
            ->from('cases')
            ->where('cases.organization_id', $context->organization->id)
            ->where(fn ($w) => $w
                ->where('cases.advocate_id', $context->user->id)
                ->orWhereIn('cases.id', fn ($m) => $m->select('case_members.case_id')
                    ->from('case_members')
                    ->where('case_members.user_id', $context->user->id)));
    }

    private function requestedPractice(): ?string
    {
        $value = request()?->header(self::HEADER);

        return is_string($value) && $value !== '' ? trim($value) : null;
    }
}

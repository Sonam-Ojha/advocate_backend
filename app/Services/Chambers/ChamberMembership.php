<?php

namespace App\Services\Chambers;

use App\Enums\ChamberActivityType;
use App\Enums\HearingStatus;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\OrganizationType;
use App\Enums\TaskStatus;
use App\Models\Client;
use App\Models\Hearing;
use App\Models\LegalCase;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use App\Services\Messaging\Groups;
use App\Services\Practice\AdvocateStatistics;
use App\Services\Practice\PracticeContext;
use App\Services\Reminders\HearingReminders;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Chamber creation and membership changes (Phase 08): roles, custom
 * permissions, removal and leaving. Removing a member ends their access at
 * once (PracticeAccess checks the membership on every request) and moves
 * their work to another member in the same transaction.
 */
class ChamberMembership
{
    public function __construct(
        private readonly ChamberPermissions $permissions,
        private readonly ChamberAudit $audit,
        private readonly ChamberNotices $notices,
        private readonly ChamberStatistics $statistics,
        private readonly AdvocateStatistics $advocateStatistics,
        private readonly HearingReminders $reminders,
    ) {}

    /**
     * @param  array<string, mixed>  $details  name, description, city, court, email, phone
     */
    public function create(User $owner, array $details): Organization
    {
        $organization = DB::transaction(function () use ($owner, $details) {
            $organization = Organization::query()->create([
                ...$details,
                'slug' => Str::slug(Str::limit($details['name'], 40, '')).'-'.Str::lower(Str::random(6)),
                'type' => OrganizationType::Chamber,
                'owner_id' => $owner->id,
                'default_locale' => $owner->preferred_locale ?: config('app.locale'),
                'timezone' => (string) config('legalworkspace.practice.default_timezone'),
            ]);
            $owner->joinOrganization($organization, MembershipRole::Owner);
            $this->audit->log($organization, ChamberActivityType::ChamberCreated, $owner, null,
                ['type' => 'chamber', 'uuid' => $organization->uuid, 'label' => $organization->name]);

            return $organization;
        });
        $this->statistics->refresh($organization);

        return $organization;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public function update(PracticeContext $context, array $details): Organization
    {
        $organization = $context->organization;
        $organization->fill($details);
        $changed = array_keys($organization->getDirty());
        $organization->save();
        if ($changed !== []) {
            $this->audit->log($organization, ChamberActivityType::ChamberUpdated, $context->user, null,
                ['type' => 'chamber', 'uuid' => $organization->uuid, 'label' => $organization->name], ['fields' => $changed]);
        }

        return $organization;
    }

    /**
     * Role and / or custom permissions of a member.
     *
     * @param  array{role?: string, permissions?: array<int, string>|null}  $changes
     */
    public function updateMember(PracticeContext $context, User $member, array $changes): void
    {
        $organization = $context->organization;
        $this->guardTarget($context, $member);
        $pivot = $this->membership($organization, $member);
        $current = MembershipRole::from($pivot->role);
        $updates = [];

        if (array_key_exists('role', $changes) && $changes['role'] !== $current->value) {
            $updates['role'] = $changes['role'];
            $this->audit->log($organization, ChamberActivityType::MemberRoleChanged, $context->user, $member, null,
                ['from' => $current->value, 'to' => $changes['role']]);
        }
        if (array_key_exists('permissions', $changes)) {
            $new = $changes['permissions'] === null ? null : array_values(array_intersect($this->permissions->all(), $changes['permissions']));
            $old = $this->permissions->decode($pivot->permissions);
            if ($new !== $old) {
                $updates['permissions'] = $new === null ? null : json_encode($new);
                $this->audit->log($organization, ChamberActivityType::MemberPermissionsChanged, $context->user, $member, null,
                    ['permissions' => $new]);
            }
        }

        if ($updates !== []) {
            $organization->members()->updateExistingPivot($member->id, $updates);
            $this->notices->send($member, $organization, 'role_changed', [], 'chamber-access:'.$organization->uuid.':'.$member->uuid.':'.now()->format('Uu'));
            $this->statistics->refresh($organization);
        }
    }

    /**
     * Removes a member and moves their work to $reassignTo (default: the owner).
     *
     * @return array{cases: int, clients: int, hearings: int, tasks: int}
     */
    public function remove(PracticeContext $context, User $member, ?User $reassignTo): array
    {
        $this->guardTarget($context, $member);

        return $this->end($context->organization, $member, $reassignTo, $context->user, ChamberActivityType::MemberRemoved);
    }

    /** @return array{cases: int, clients: int, hearings: int, tasks: int} */
    public function leave(PracticeContext $context): array
    {
        if ($context->isOwner()) {
            ApiAbort::with(__('chambers.owner_cannot_leave'), 'owner_cannot_leave', 409);
        }

        return $this->end($context->organization, $context->user, null, $context->user, ChamberActivityType::MemberLeft);
    }

    /** @return array{cases: int, clients: int, hearings: int, tasks: int} */
    private function end(Organization $organization, User $member, ?User $reassignTo, User $actor, ChamberActivityType $type): array
    {
        $target = $reassignTo ?? $organization->owner;
        if ($target === null || $target->id === $member->id) {
            throw ValidationException::withMessages(['reassign_to' => [__('chambers.validation.reassign_self')]]);
        }
        $orgId = $organization->id;

        [$counts, $caseIds] = DB::transaction(function () use ($organization, $member, $target, $actor, $orgId, $type) {
            $organization->members()->updateExistingPivot($member->id, [
                'status' => MembershipStatus::Removed->value,
                'removed_at' => now(),
                'removed_by' => $actor->id,
            ]);

            $caseIds = LegalCase::query()->where('organization_id', $orgId)->where('advocate_id', $member->id)->pluck('id');
            $hearingCaseIds = Hearing::query()->where('organization_id', $orgId)->where('assigned_to', $member->id)->pluck('case_id');
            $teamCaseIds = DB::table('case_members')->join('cases', 'cases.id', '=', 'case_members.case_id')
                ->where('cases.organization_id', $orgId)->where('case_members.user_id', $member->id)->pluck('cases.id');

            $counts = [
                'cases' => LegalCase::query()->whereIn('id', $caseIds)->update(['advocate_id' => $target->id]),
                'clients' => Client::query()->where('organization_id', $orgId)->where('advocate_id', $member->id)->update(['advocate_id' => $target->id]),
                'hearings' => Hearing::query()->where('organization_id', $orgId)->where('assigned_to', $member->id)
                    ->where('status', HearingStatus::Scheduled->value)->update(['assigned_to' => $target->id]),
                'tasks' => Task::query()->where('organization_id', $orgId)->where('assigned_to', $member->id)
                    ->where('status', '!=', TaskStatus::Completed->value)->update(['assigned_to' => $target->id]),
            ];
            // Past hearings keep their history but no longer point at the member.
            Hearing::query()->where('organization_id', $orgId)->where('assigned_to', $member->id)->update(['assigned_to' => null]);
            DB::table('case_members')->whereIn('case_id', $teamCaseIds)->where('user_id', $member->id)->delete();
            // The reassignee joins the teams the member was on, so the work stays visible to them.
            foreach ($teamCaseIds->merge($hearingCaseIds)->unique() as $caseId) {
                if (! LegalCase::query()->whereKey($caseId)->where('advocate_id', $target->id)->exists()) {
                    DB::table('case_members')->insertOrIgnore(['case_id' => $caseId, 'user_id' => $target->id, 'added_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
                }
            }

            $this->audit->log($organization, $type, $actor, $member, null, ['reassigned_to' => $target->uuid, 'counts' => $counts]);

            return [$counts, $caseIds->merge($hearingCaseIds)->merge($teamCaseIds)->unique()];
        });

        LegalCase::query()->whereIn('id', $caseIds)->get()->each(fn (LegalCase $case) => $this->reminders->planCase($case));
        // Phase 14: leaving a chamber also means leaving its private groups.
        app(Groups::class)->chamberMemberLeft($organization, $member);
        if ($type === ChamberActivityType::MemberRemoved) {
            $this->notices->send($member, $organization, 'removed', [], 'chamber-removed:'.$organization->uuid.':'.$member->uuid.':'.now()->format('Uu'));
        }
        $this->advocateStatistics->refresh($member->id);
        $this->advocateStatistics->refresh($target->id);
        $this->statistics->refresh($organization);

        return $counts;
    }

    /** The owner cannot be changed or removed; members use "leave" for themselves. */
    private function guardTarget(PracticeContext $context, User $member): void
    {
        if ($member->id === $context->organization->owner_id) {
            ApiAbort::with(__('chambers.owner_locked'), 'owner_locked', 409);
        }
        if ($member->id === $context->user->id) {
            ApiAbort::with(__('chambers.cannot_change_self'), 'cannot_change_self', 409);
        }
    }

    private function membership(Organization $organization, User $member): object
    {
        return $organization->activeMembers()->where('users.id', $member->id)->firstOrFail()->pivot;
    }
}

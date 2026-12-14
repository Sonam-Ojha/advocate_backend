<?php

namespace App\Services\Practice;

use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Models\Organization;
use App\Models\User;

/**
 * The practice (organization) a request works in, the signed-in member's role
 * and their effective permissions there, resolved once per request by
 * PracticeAccess::context() (the X-Practice header picks the practice).
 */
final class PracticeContext
{
    /**
     * @param  array<int, string>  $permissions  ChamberPermission values
     */
    public function __construct(
        public readonly User $user,
        public readonly Organization $organization,
        public readonly MembershipRole $role,
        public readonly array $permissions = [],
    ) {}

    public function can(ChamberPermission $permission): bool
    {
        return in_array($permission->value, $this->permissions, true);
    }

    /**
     * Members with "practice.view_all" (owners, admins, senior advocates by
     * default) see every record of the practice; others only the records
     * assigned to them (responsible advocate, case team, assignee).
     */
    public function seesWholePractice(): bool
    {
        return $this->can(ChamberPermission::ViewAll);
    }

    public function isOwner(): bool
    {
        return $this->role === MembershipRole::Owner;
    }
}

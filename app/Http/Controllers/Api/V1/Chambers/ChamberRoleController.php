<?php

namespace App\Http\Controllers\Api\V1\Chambers;

use App\Enums\ChamberActivityType;
use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chambers\RolePermissionsRequest;
use App\Services\Chambers\ChamberAudit;
use App\Services\Chambers\ChamberNotices;
use App\Services\Chambers\ChamberPermissions;
use App\Services\Practice\PracticeAccess;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Role permissions of one chamber (Phase 08). Owner and admin always hold
 * every permission; the other roles start from the defaults in
 * config('legalworkspace.chambers.role_permissions') and can be customized.
 */
class ChamberRoleController extends Controller
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ChamberPermissions $permissions,
        private readonly ChamberAudit $audit,
        private readonly ChamberNotices $notices,
    ) {}

    /** GET /api/v1/chambers/{chamber}/roles */
    public function index(Request $request, string $chamber): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);

        return ApiResponse::success($this->payload($context));
    }

    /** PUT /api/v1/chambers/{chamber}/roles/{role} */
    public function update(RolePermissionsRequest $request, string $chamber, string $role): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ManageMembers);
        $target = $this->editable($role);
        $permissions = array_values(array_intersect($this->permissions->all(), $request->validated('permissions')));

        $this->permissions->setForRole($context->organization, $target, $permissions);
        $this->audit->log($context->organization, ChamberActivityType::RolePermissionsChanged, $context->user, null,
            ['type' => 'role', 'uuid' => $target->value, 'label' => $target->value], ['role' => $target->value, 'permissions' => $permissions]);
        $this->tellRole($context, $target);

        return ApiResponse::success($this->payload($context), __('chambers.role_saved'));
    }

    /** DELETE /api/v1/chambers/{chamber}/roles/{role} */
    public function destroy(Request $request, string $chamber, string $role): JsonResponse
    {
        $context = $this->practice->chamberContext($request->user(), $chamber);
        $this->practice->authorize($context, ChamberPermission::ManageMembers);
        $target = $this->editable($role);

        if ($this->permissions->isRoleCustomized($context->organization, $target)) {
            $this->permissions->resetRole($context->organization, $target);
            $this->audit->log($context->organization, ChamberActivityType::RolePermissionsReset, $context->user, null,
                ['type' => 'role', 'uuid' => $target->value, 'label' => $target->value], ['role' => $target->value]);
            $this->tellRole($context, $target);
        }

        return ApiResponse::success($this->payload($context), __('chambers.role_reset'));
    }

    private function editable(string $role): MembershipRole
    {
        $target = MembershipRole::tryFrom($role);
        if ($target === null || ! in_array($target, MembershipRole::assignable(), true)) {
            throw ValidationException::withMessages(['role' => [__('chambers.role_not_editable')]]);
        }

        return $target;
    }

    /** Members of the role without their own permission list are told their access changed. */
    private function tellRole(PracticeContext $context, MembershipRole $role): void
    {
        $stamp = now()->format('Uu');
        $context->organization->activeMembers()->wherePivot('role', $role->value)->wherePivotNull('permissions')->get()
            ->each(fn ($user) => $user->id === $context->user->id ? null : $this->notices->send($user, $context->organization, 'role_changed', [],
                "chamber-access:{$context->organization->uuid}:{$user->uuid}:{$stamp}"));
    }

    /** @return array<string, mixed> */
    private function payload(PracticeContext $context): array
    {
        $organization = $context->organization->refresh();

        return [
            'roles' => array_map(fn (MembershipRole $role) => [
                'role' => $role->value,
                'permissions' => $this->permissions->forRole($organization, $role),
                'customized' => ! $role->hasEverything() && $this->permissions->isRoleCustomized($organization, $role),
            ], MembershipRole::cases()),
            'permissions' => $this->permissions->all(),
            'assignable_roles' => array_map(fn (MembershipRole $r) => $r->value, MembershipRole::assignable()),
        ];
    }
}

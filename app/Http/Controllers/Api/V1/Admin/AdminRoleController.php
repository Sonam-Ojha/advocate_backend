<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AdminPermission;
use App\Http\Controllers\Controller;
use App\Models\AdminRole;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\AdminRoles;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin roles and their permissions (Phase 16, D2). Nobody can put a permission they do not hold into a role. */
class AdminRoleController extends Controller
{
    public function __construct(
        private readonly AdminRoles $roles,
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/roles — roles, the permission registry and what the reader may grant. */
    public function index(Request $request): JsonResponse
    {
        $this->roles->ensurePresets();
        $roles = AdminRole::query()->withCount('admins')->orderByDesc('is_preset')->orderBy('id')->get();
        $modules = [];
        foreach (AdminPermission::cases() as $permission) {
            $modules[$permission->module()][] = $permission->action();
        }

        return ApiResponse::success([
            'roles' => $roles->map(fn (AdminRole $role) => $this->payload($role))->values(),
            'modules' => array_map(fn ($module, $actions) => ['key' => $module, 'actions' => $actions], array_keys($modules), $modules),
            'grantable' => $this->access->permissions($request->user()),
        ]);
    }

    /** POST /api/v1/admin/roles {name, description?, permissions[]} */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $actor = $request->user();
        $role = $this->roles->create($data['name'], $data['description'] ?? null, $data['permissions'], $this->access->permissions($actor), $actor);
        $this->audit->record('roles.create', 'roles', ['type' => 'admin_role', 'uuid' => $role->uuid], null,
            ['name' => $role->name, 'permissions' => $role->permissionList()]);

        return ApiResponse::success($this->payload($role->loadCount('admins')), __('admin.messages.role_saved'), 201);
    }

    /** PATCH /api/v1/admin/roles/{role} */
    public function update(Request $request, string $role): JsonResponse
    {
        $role = AdminRole::query()->where('uuid', $role)->firstOrFail();
        $data = $this->validated($request, false);
        $before = ['name' => $role->name, 'permissions' => $role->permissionList()];
        $this->roles->update($role, $data['name'] ?? null, $data['description'] ?? null, $data['permissions'] ?? null,
            $this->access->permissions($request->user()));
        $this->access->forget();
        $this->audit->record('roles.update', 'roles', ['type' => 'admin_role', 'uuid' => $role->uuid], $before,
            ['name' => $role->name, 'permissions' => $role->permissionList()]);

        return ApiResponse::success($this->payload($role->loadCount('admins')), __('admin.messages.role_saved'));
    }

    /** DELETE /api/v1/admin/roles/{role} — custom roles that nobody holds. */
    public function destroy(string $role): JsonResponse
    {
        $role = AdminRole::query()->where('uuid', $role)->firstOrFail();
        $before = ['name' => $role->name, 'permissions' => $role->permissionList()];
        $uuid = $role->uuid;
        $this->roles->delete($role);
        $this->audit->record('roles.delete', 'roles', ['type' => 'admin_role', 'uuid' => $uuid], $before);

        return ApiResponse::success(null, __('admin.messages.role_deleted'));
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'min:2', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => [$creating ? 'required' : 'sometimes', 'array', 'max:'.count(AdminPermission::cases())],
            'permissions.*' => ['string', Rule::in(AdminPermission::values())],
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(AdminRole $role): array
    {
        return [
            'uuid' => $role->uuid,
            'key' => $role->key,
            'name' => $this->roles->displayName($role),
            'description' => $role->is_preset ? __("admin.roles.preset_descriptions.{$role->key}") : $role->description,
            'is_preset' => $role->is_preset,
            'permissions' => $role->permissionList(),
            'admins_count' => (int) ($role->admins_count ?? 0),
        ];
    }
}

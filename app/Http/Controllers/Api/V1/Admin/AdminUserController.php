<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\AdminInvitationStatus;
use App\Enums\AdminLevel;
use App\Enums\AdminStatus;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Models\AdminInvitation;
use App\Models\AdminRole;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminInvitations;
use App\Services\Admin\AdminRoles;
use App\Services\Admin\AdminUsers;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin accounts (Phase 16; SUPER_ADMIN_REQUIREMENTS §2–§3): list, create a console-only account, invite an existing
 * advocate, change role, suspend / restore / revoke, transfer ownership. Owner protection and escalation checks live in
 * AdminUsers; this controller only validates input and shapes output (account-level data only).
 */
class AdminUserController extends Controller
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminUsers $users,
        private readonly AdminRoles $roles,
        private readonly AdminInvitations $invitations,
    ) {}

    /** GET /api/v1/admin/admins — search, status, role. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(AdminStatus::class)],
            'role' => ['nullable', 'uuid'],
        ]);
        $this->roles->ensurePresets();
        // Bootstrap Super Admin accounts get their row before the list is read.
        User::role(PlatformRole::SuperAdmin->value)->whereDoesntHave('platformAdmin')->get()->each(fn (User $u) => $this->access->for($u));

        $search = trim((string) ($data['search'] ?? ''));
        $page = PlatformAdmin::query()->with(['user', 'role', 'grantedBy'])
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($data['role'] ?? null, fn (Builder $q, $role) => $q->whereHas('role', fn (Builder $r) => $r->where('uuid', $role)))
            ->when($search !== '', fn (Builder $q) => $q->whereHas('user', fn (Builder $u) => Like::any($u, ['name', 'email'], $search)))
            ->orderByRaw('CASE WHEN owner_slot = 1 THEN 0 ELSE 1 END')->orderBy('id')
            ->paginate(Paginated::perPage($request));
        $me = $request->user();

        return ApiResponse::success([
            ...Paginated::make($page, fn (PlatformAdmin $admin) => $this->payload($admin, $me)),
            'invitations' => AdminInvitation::query()->with(['user', 'role'])->where('status', AdminInvitationStatus::Pending)
                ->where('expires_at', '>', now())->latest('id')->limit(50)->get()
                ->map(fn (AdminInvitation $i) => [
                    'uuid' => $i->uuid,
                    'name' => $i->user?->name,
                    'email' => $i->user?->email,
                    'role' => ['uuid' => $i->role?->uuid, 'name' => $this->roles->displayName($i->role)],
                    'expires_at' => $i->expires_at->toIso8601String(),
                    'created_at' => $i->created_at?->toIso8601String(),
                ])->values(),
        ]);
    }

    /** POST /api/v1/admin/admins {name, email, role} — a console-only account; it sets its password through "Forgot password". */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'role' => ['required', 'uuid'],
        ]);
        $role = AdminRole::query()->where('uuid', $data['role'])->firstOrFail();
        $admin = $this->users->createAccount($data['name'], strtolower($data['email']), $role, $request->user());

        return ApiResponse::success($this->payload($admin, $request->user()), __('admin.messages.admin_created'), 201);
    }

    /** POST /api/v1/admin/admins/invitations {email, role, message?} — invite an existing advocate (matched by verified email). */
    public function invite(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role' => ['required', 'uuid'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);
        $role = AdminRole::query()->where('uuid', $data['role'])->firstOrFail();
        $advocate = User::query()->where('email', strtolower($data['email']))->whereNotNull('email_verified_at')->first();
        if ($advocate === null) {
            // Same answer whatever the reason, so the console does not become an account lookup.
            return ApiResponse::error(__('admin.errors.invite_advocates_only'), 'invite_advocates_only', 422);
        }
        $invitation = $this->invitations->invite($advocate, $role, $data['message'] ?? null, $request->user());

        return ApiResponse::success(['uuid' => $invitation->uuid], __('admin.messages.invited'), 201);
    }

    /** DELETE /api/v1/admin/admins/invitations/{invitation} */
    public function cancelInvitation(string $invitation): JsonResponse
    {
        $this->invitations->cancel(AdminInvitation::query()->where('uuid', $invitation)->firstOrFail());

        return ApiResponse::success(null, __('admin.messages.invitation_cancelled'));
    }

    /** PATCH /api/v1/admin/admins/{admin}/role {role} */
    public function changeRole(Request $request, string $admin): JsonResponse
    {
        $data = $request->validate(['role' => ['required', 'uuid']]);
        $row = $this->find($admin);
        $role = AdminRole::query()->where('uuid', $data['role'])->firstOrFail();
        $this->users->changeRole($row, $role, $request->user());

        return ApiResponse::success($this->payload($row->fresh(['user', 'role', 'grantedBy']), $request->user()), __('admin.messages.admin_updated'));
    }

    /** POST /api/v1/admin/admins/{admin}/status {status: active|suspended|revoked, reason} */
    public function setStatus(Request $request, string $admin): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(AdminStatus::class)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $row = $this->find($admin);
        $this->users->setStatus($row, AdminStatus::from($data['status']), $data['reason'], $request->user());

        return ApiResponse::success($this->payload($row->fresh(['user', 'role', 'grantedBy']), $request->user()), __('admin.messages.admin_updated'));
    }

    /** POST /api/v1/admin/admins/{admin}/transfer-ownership {reason} — the Owner Admin only. */
    public function transferOwnership(Request $request, string $admin): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->users->transferOwnership($this->find($admin), $request->user(), $data['reason']);

        return ApiResponse::success(null, __('admin.messages.ownership_transferred'));
    }

    private function find(string $uuid): PlatformAdmin
    {
        return PlatformAdmin::query()->with(['user', 'role'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(PlatformAdmin $admin, User $me): array
    {
        $user = $admin->user;

        return [
            'uuid' => $admin->uuid,
            'user' => ['uuid' => $user?->uuid, 'name' => $user?->name, 'email' => $user?->email, 'status' => $user?->status?->value,
                'is_advocate' => (bool) $user?->hasRole(PlatformRole::Advocate->value), 'last_login_at' => $user?->last_login_at?->toIso8601String()],
            'level' => $admin->level->value,
            'is_owner' => $admin->level === AdminLevel::Owner,
            'is_me' => $admin->user_id === $me->id,
            'role' => $admin->role === null ? null : ['uuid' => $admin->role->uuid, 'key' => $admin->role->key, 'name' => $this->roles->displayName($admin->role)],
            'status' => $admin->status->value,
            // Phase 19 (D2): shown on the admin list; the Owner Admin resets it (POST admin/admins/{uuid}/reset-two-factor).
            'two_factor' => ['enabled' => $admin->hasTwoFactor(), 'confirmed_at' => $admin->two_factor_confirmed_at?->toIso8601String()],
            'status_reason' => $admin->status_reason,
            'status_changed_at' => $admin->status_changed_at?->toIso8601String(),
            'granted_by' => $admin->grantedBy?->name,
            'granted_at' => $admin->granted_at?->toIso8601String(),
        ];
    }
}

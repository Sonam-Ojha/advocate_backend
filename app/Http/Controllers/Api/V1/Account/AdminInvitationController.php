<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Enums\AdminInvitationStatus;
use App\Http\Controllers\Controller;
use App\Models\AdminInvitation;
use App\Services\Admin\AdminInvitations;
use App\Services\Admin\AdminRoles;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An advocate's own admin invitations (Phase 16; SUPER_ADMIN_REQUIREMENTS §3.2): see, accept, decline. Only the invited
 * account can answer; accepting gives console access on the website (the app never shows the console).
 */
class AdminInvitationController extends Controller
{
    public function __construct(
        private readonly AdminInvitations $invitations,
        private readonly AdminRoles $roles,
    ) {}

    /** GET /api/v1/account/admin-invitations */
    public function index(Request $request): JsonResponse
    {
        $this->invitations->expireOld();
        $items = AdminInvitation::query()->with(['role', 'inviter'])->where('user_id', $request->user()->id)
            ->where('status', AdminInvitationStatus::Pending)->latest('id')->get();

        return ApiResponse::success(['items' => $items->map(fn (AdminInvitation $i) => [
            'uuid' => $i->uuid,
            'role' => $this->roles->displayName($i->role),
            'permissions' => $i->role?->permissionList() ?? [],
            'invited_by' => $i->inviter?->name,
            'message' => $i->message,
            'expires_at' => $i->expires_at->toIso8601String(),
        ])->values()]);
    }

    /** POST /api/v1/account/admin-invitations/{invitation}/accept */
    public function accept(Request $request, string $invitation): JsonResponse
    {
        $this->invitations->accept($this->find($request, $invitation), $request->user());

        return ApiResponse::success(null, __('admin.messages.invitation_accepted'));
    }

    /** POST /api/v1/account/admin-invitations/{invitation}/reject */
    public function reject(Request $request, string $invitation): JsonResponse
    {
        $this->invitations->reject($this->find($request, $invitation), $request->user());

        return ApiResponse::success(null, __('admin.messages.invitation_rejected'));
    }

    private function find(Request $request, string $uuid): AdminInvitation
    {
        return AdminInvitation::query()->with(['role', 'inviter'])->where('uuid', $uuid)
            ->where('user_id', $request->user()->id)->firstOrFail();
    }
}

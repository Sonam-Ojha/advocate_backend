<?php

namespace App\Services\Admin;

use App\Enums\AdminInvitationStatus;
use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\AdminInvitation;
use App\Models\AdminRole;
use App\Models\User;
use App\Support\Api\ApiAbort;
use Illuminate\Support\Facades\DB;

/**
 * Inviting existing advocates to the console (Phase 16; SUPER_ADMIN_REQUIREMENTS §3). Only an active advocate account without
 * admin access can be invited; one pending invitation per advocate (a new one replaces it). The invited advocate answers in
 * their own signed-in session — the invitation has no token that grants anything by itself.
 */
class AdminInvitations
{
    public function __construct(
        private readonly AdminAccess $access,
        private readonly AdminUsers $users,
        private readonly AdminAudit $audit,
        private readonly AdminNotices $notices,
    ) {}

    public function invite(User $advocate, AdminRole $role, ?string $message, User $actor): AdminInvitation
    {
        if (! $advocate->hasRole(PlatformRole::Advocate->value) || $advocate->status !== UserStatus::Active) {
            ApiAbort::with(__('admin.errors.invite_advocates_only'), 'invite_advocates_only', 422);
        }
        if ($this->access->for($advocate) !== null) {
            ApiAbort::with(__('admin.errors.already_admin'), 'already_admin', 422);
        }
        $this->users->ensureAssignable($role, $actor);

        $invitation = DB::transaction(function () use ($advocate, $role, $message, $actor) {
            AdminInvitation::query()->where('user_id', $advocate->id)->where('status', AdminInvitationStatus::Pending)
                ->update(['status' => AdminInvitationStatus::Cancelled->value, 'answered_at' => now()]);

            return AdminInvitation::query()->create([
                'user_id' => $advocate->id,
                'admin_role_id' => $role->id,
                'invited_by' => $actor->id,
                'status' => AdminInvitationStatus::Pending,
                'message' => $message,
                'expires_at' => now()->addDays(max(1, (int) config('legalworkspace.admin.invitation_ttl_days', 7))),
            ]);
        });
        $this->audit->record('admins.invited', 'admins', ['type' => 'user', 'uuid' => $advocate->uuid], null, ['role' => $role->key]);
        $this->notices->invited($advocate, $invitation, $actor);

        return $invitation;
    }

    public function cancel(AdminInvitation $invitation): void
    {
        $this->ensurePending($invitation);
        $invitation->forceFill(['status' => AdminInvitationStatus::Cancelled, 'answered_at' => now()])->save();
        $this->audit->record('admins.invitation_cancelled', 'admins', ['type' => 'user', 'uuid' => $invitation->user?->uuid]);
    }

    /** The invited advocate accepts in their own session. A password is required for console access (D3). */
    public function accept(AdminInvitation $invitation, User $user): void
    {
        $this->ensureOwn($invitation, $user);
        $this->ensurePending($invitation);
        if (! $user->hasPassword()) {
            ApiAbort::with(__('admin.errors.password_required'), 'password_required', 422);
        }
        $inviter = $invitation->inviter;
        DB::transaction(function () use ($invitation, $user, $inviter) {
            $invitation->forceFill(['status' => AdminInvitationStatus::Accepted, 'answered_at' => now()])->save();
            $this->users->grant($user, $invitation->role, $inviter ?? $user);
        });
        $this->audit->record('admins.invitation_accepted', 'admins', ['type' => 'user', 'uuid' => $user->uuid], null, ['role' => $invitation->role?->key], actor: $user);
        if ($inviter !== null) {
            $this->notices->invitationAnswered($inviter, $invitation, $user, true);
        }
    }

    public function reject(AdminInvitation $invitation, User $user): void
    {
        $this->ensureOwn($invitation, $user);
        $this->ensurePending($invitation);
        $invitation->forceFill(['status' => AdminInvitationStatus::Rejected, 'answered_at' => now()])->save();
        $this->audit->record('admins.invitation_rejected', 'admins', ['type' => 'user', 'uuid' => $user->uuid], actor: $user);
        if ($invitation->inviter !== null) {
            $this->notices->invitationAnswered($invitation->inviter, $invitation, $user, false);
        }
    }

    /** Marks pending invitations past their expiry (also done lazily when an invitation is read). */
    public function expireOld(): int
    {
        return AdminInvitation::query()->where('status', AdminInvitationStatus::Pending)->where('expires_at', '<=', now())
            ->update(['status' => AdminInvitationStatus::Expired->value]);
    }

    private function ensureOwn(AdminInvitation $invitation, User $user): void
    {
        if ($invitation->user_id !== $user->id) {
            ApiAbort::with(__('api.not_found'), 'not_found', 404);
        }
    }

    private function ensurePending(AdminInvitation $invitation): void
    {
        if ($invitation->status === AdminInvitationStatus::Pending && $invitation->expires_at->isPast()) {
            $invitation->forceFill(['status' => AdminInvitationStatus::Expired])->save();
        }
        if ($invitation->status !== AdminInvitationStatus::Pending) {
            ApiAbort::with(__('admin.errors.invitation_closed'), 'invitation_closed', 422);
        }
    }
}

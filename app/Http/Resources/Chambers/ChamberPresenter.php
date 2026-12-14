<?php

namespace App\Http\Resources\Chambers;

use App\Enums\ChamberInvitationStatus;
use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Models\ChamberActivity;
use App\Models\ChamberInvitation;
use App\Models\User;
use App\Services\Chambers\ChamberPermissions;
use App\Services\Practice\PracticeContext;
use Illuminate\Support\Carbon;

/**
 * JSON shapes of the chamber API (Phase 08, docs/CHAMBERS.md): Chamber,
 * Member, Invitation, AuditEntry and Practice. Internal ids never leave the
 * server; member contact details only for callers who manage or invite
 * members; invitees see a masked contact.
 */
class ChamberPresenter
{
    public function __construct(private readonly ChamberPermissions $permissions) {}

    /** @return array<string, mixed> */
    public function chamber(PracticeContext $context): array
    {
        $org = $context->organization;
        $owner = $org->owner;

        return [
            'uuid' => $org->uuid,
            'name' => $org->name,
            'description' => $org->description,
            'city' => $org->city,
            'court' => $org->court,
            'email' => $org->email,
            'phone' => $org->phone,
            'owner' => $owner ? ['uuid' => $owner->uuid, 'name' => $owner->name] : null,
            'role' => $context->role->value,
            'permissions' => $context->permissions,
            'counts' => [
                'members' => $org->activeMembers()->count(),
                'pending_invitations' => $org->chamberInvitations()
                    ->where('status', ChamberInvitationStatus::Pending->value)->where('expires_at', '>', now())->count(),
            ],
            'created_at' => $org->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function member(PracticeContext $context, User $member): array
    {
        $role = MembershipRole::tryFrom((string) $member->pivot->role) ?? MembershipRole::Staff;
        $custom = $this->permissions->decode($member->pivot->permissions);
        $showContact = $context->can(ChamberPermission::ManageMembers) || $context->can(ChamberPermission::InviteMembers);

        return [
            'uuid' => $member->uuid,
            'name' => $member->name,
            'role' => $role->value,
            'permissions' => $this->permissions->effective($context->organization, $role, $member->pivot->permissions),
            'custom_permissions' => $custom !== null && ! $role->hasEverything(),
            'is_owner' => $member->id === $context->organization->owner_id,
            'me' => $member->id === $context->user->id,
            'joined_at' => $member->pivot->joined_at ? Carbon::parse($member->pivot->joined_at)->toIso8601String() : null,
            ...($showContact ? ['email' => $member->email, 'phone' => $member->phone] : []),
        ];
    }

    /** @return array<string, mixed> */
    public function invitation(ChamberInvitation $invitation, bool $forInvitee = false): array
    {
        $organization = $invitation->organization;
        $inviter = $invitation->inviter;

        return [
            'uuid' => $invitation->uuid,
            'chamber' => $organization ? ['uuid' => $organization->uuid, 'name' => $organization->name] : null,
            'contact' => $forInvitee ? $invitation->maskedContact() : $invitation->contact,
            'contact_type' => $invitation->contact_type,
            'role' => $invitation->role->value,
            'status' => $invitation->effectiveStatus()->value,
            'message' => $invitation->message,
            'invited_by' => $inviter ? ['uuid' => $inviter->uuid, 'name' => $inviter->name] : null,
            'expires_at' => $invitation->expires_at->toIso8601String(),
            'responded_at' => $invitation->responded_at?->toIso8601String(),
            'created_at' => $invitation->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function audit(ChamberActivity $entry): array
    {
        $person = fn (?User $user) => $user ? ['uuid' => $user->uuid, 'name' => $user->name] : null;

        return [
            'uuid' => $entry->uuid,
            'type' => $entry->type->value,
            'actor' => $person($entry->actor),
            'subject_user' => $person($entry->subjectUser),
            'subject' => $entry->subject_type ? [
                'type' => $entry->subject_type,
                'uuid' => $entry->subject_uuid,
                'label' => $entry->subject_label,
            ] : null,
            'properties' => $entry->properties,
            'created_at' => $entry->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function practice(PracticeContext $context, ?string $defaultUuid): array
    {
        $org = $context->organization;

        return [
            'uuid' => $org->uuid,
            'name' => $org->name,
            'type' => $org->type?->value,
            'role' => $context->role->value,
            'permissions' => $context->permissions,
            'is_default' => $org->uuid === $defaultUuid,
            'members' => $org->activeMembers()->count(),
        ];
    }
}

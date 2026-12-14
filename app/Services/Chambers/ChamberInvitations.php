<?php

namespace App\Services\Chambers;

use App\Enums\ChamberActivityType;
use App\Enums\ChamberInvitationStatus;
use App\Enums\ChamberPermission;
use App\Enums\MembershipRole;
use App\Enums\OrganizationStatus;
use App\Enums\PlatformRole;
use App\Models\ChamberInvitation;
use App\Models\Organization;
use App\Models\User;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chamber invitations (Phase 08).
 *
 * The chamber invites a mobile number (E.164) or an email; the answer is the
 * same whether or not an account exists. An existing advocate account whose
 * verified number or email matches gets an in-app notification; anyone
 * registering later sees the invitation after signing in. Accepting needs
 * the same match. Since Phase 09 an email matches only once the account has
 * proved it owns the address (`email_verified_at`, App\Services\Account\EmailVerification). Invitations expire after
 * config('legalworkspace.chambers.invitation_ttl_days').
 */
class ChamberInvitations
{
    public function __construct(
        private readonly ChamberAudit $audit,
        private readonly ChamberNotices $notices,
        private readonly ChamberStatistics $statistics,
    ) {}

    /** @return array{type: string, value: string}|null */
    public static function normalizeContact(string $contact): ?array
    {
        $contact = trim($contact);
        $compact = preg_replace('/[\s\-()]/', '', $contact) ?? '';
        if (preg_match('/^\+[1-9]\d{7,14}$/', $compact)) {
            return ['type' => 'phone', 'value' => $compact];
        }
        if (filter_var($contact, FILTER_VALIDATE_EMAIL) && mb_strlen($contact) <= 191) {
            return ['type' => 'email', 'value' => mb_strtolower($contact)];
        }

        return null;
    }

    public function invite(PracticeContext $context, string $contact, MembershipRole $role, ?string $message): ChamberInvitation
    {
        $organization = $context->organization;
        $normalized = self::normalizeContact($contact) ?? throw ValidationException::withMessages(['contact' => [__('chambers.validation.contact')]]);
        if ($role === MembershipRole::SeniorAdvocate && ! $context->can(ChamberPermission::ManageMembers)) {
            throw ValidationException::withMessages(['role' => [__('chambers.validation.senior_needs_manager')]]);
        }
        if ($this->matchingUsers($normalized)->whereIn('users.id', $organization->activeMembers()->select('users.id'))->exists()) {
            throw ValidationException::withMessages(['contact' => [__('chambers.validation.already_member')]]);
        }
        $this->expireDue($organization);
        if ($organization->chamberInvitations()->where('status', ChamberInvitationStatus::Pending->value)->where('contact', $normalized['value'])->exists()) {
            throw ValidationException::withMessages(['contact' => [__('chambers.validation.already_invited')]]);
        }

        $invitation = DB::transaction(function () use ($context, $organization, $normalized, $role, $message) {
            $invitation = ChamberInvitation::query()->forceCreate([
                'status' => ChamberInvitationStatus::Pending,
                'organization_id' => $organization->id,
                'invited_by' => $context->user->id,
                'contact_type' => $normalized['type'],
                'contact' => $normalized['value'],
                'role' => $role,
                'message' => $message,
                'expires_at' => now()->addDays(max(1, (int) config('legalworkspace.chambers.invitation_ttl_days'))),
            ]);
            $this->audit->log($organization, ChamberActivityType::MemberInvited, $context->user, null,
                ['type' => 'invitation', 'uuid' => $invitation->uuid, 'label' => $invitation->maskedContact()],
                ['contact' => $invitation->maskedContact(), 'role' => $role->value]);

            return $invitation;
        });

        $this->matchingUsers($normalized)->get()
            ->filter(fn (User $user) => $user->hasRole(PlatformRole::Advocate->value))
            ->each(fn (User $user) => $this->notices->send($user, $organization, 'invitation',
                ['name' => $context->user->name], "chamber-invitation:{$invitation->uuid}", ['invitation' => $invitation->uuid]));
        $this->statistics->refresh($organization);

        return $invitation;
    }

    public function cancel(PracticeContext $context, ChamberInvitation $invitation): ChamberInvitation
    {
        $this->settleExpiry($invitation);
        if (! $invitation->isPending()) {
            ApiAbort::with(__('chambers.invitation_not_pending'), 'invitation_not_pending', 409);
        }
        $invitation->forceFill(['status' => ChamberInvitationStatus::Cancelled, 'responded_at' => now(), 'cancelled_by' => $context->user->id])->save();
        $this->audit->log($context->organization, ChamberActivityType::InvitationCancelled, $context->user, null,
            ['type' => 'invitation', 'uuid' => $invitation->uuid, 'label' => $invitation->maskedContact()], ['role' => $invitation->role->value]);
        $this->statistics->refresh($context->organization);

        return $invitation;
    }

    /**
     * Pending, unexpired invitations addressed to the user.
     *
     * @return Builder<ChamberInvitation>
     */
    public function forUser(User $user): Builder
    {
        return ChamberInvitation::query()
            ->where('status', ChamberInvitationStatus::Pending->value)
            ->where('expires_at', '>', now())
            ->whereHas('organization', fn (Builder $q) => $q->where('status', OrganizationStatus::Active->value))
            ->where(fn (Builder $q) => $this->addressedTo($q, $user));
    }

    /** An invitation addressed to the user in any state, or 404. */
    public function findForUser(User $user, string $uuid): ChamberInvitation
    {
        return ChamberInvitation::query()
            ->where('uuid', $uuid)
            ->where(fn (Builder $q) => $this->addressedTo($q, $user))
            ->firstOrFail();
    }

    public function accept(User $user, ChamberInvitation $invitation): Organization
    {
        if (! $user->hasRole(PlatformRole::Advocate->value)) {
            ApiAbort::with(__('chambers.invitations_advocates_only'), 'advocates_only', 403);
        }
        $this->guardAnswerable($invitation);
        $organization = $invitation->organization;

        DB::transaction(function () use ($user, $invitation, $organization) {
            $user->joinOrganization($organization, $invitation->role, $invitation->inviter);
            $invitation->forceFill(['status' => ChamberInvitationStatus::Accepted, 'responded_at' => now(), 'responded_by' => $user->id])->save();
            $this->audit->log($organization, ChamberActivityType::InvitationAccepted, $user, $user,
                ['type' => 'invitation', 'uuid' => $invitation->uuid, 'label' => $invitation->maskedContact()], ['role' => $invitation->role->value]);
        });

        $this->notifyInviter($invitation, $organization, 'invitation_accepted', $user);
        $this->statistics->refresh($organization);

        return $organization;
    }

    public function reject(User $user, ChamberInvitation $invitation): ChamberInvitation
    {
        $this->guardAnswerable($invitation);
        $organization = $invitation->organization;
        $invitation->forceFill(['status' => ChamberInvitationStatus::Rejected, 'responded_at' => now(), 'responded_by' => $user->id])->save();
        $this->audit->log($organization, ChamberActivityType::InvitationRejected, $user, $user,
            ['type' => 'invitation', 'uuid' => $invitation->uuid, 'label' => $invitation->maskedContact()], ['role' => $invitation->role->value]);
        $this->notifyInviter($invitation, $organization, 'invitation_rejected', $user);
        $this->statistics->refresh($organization);

        return $invitation;
    }

    /** Marks pending invitations past their expiry as expired (one organization, or all); returns how many. */
    public function expireDue(?Organization $organization = null): int
    {
        $count = 0;
        ChamberInvitation::query()
            ->where('status', ChamberInvitationStatus::Pending->value)
            ->where('expires_at', '<=', now())
            ->when($organization, fn (Builder $q) => $q->where('organization_id', $organization->id))
            ->with('organization')
            ->each(function (ChamberInvitation $invitation) use (&$count) {
                $this->markExpired($invitation);
                $count++;
            });

        return $count;
    }

    private function guardAnswerable(ChamberInvitation $invitation): void
    {
        $this->settleExpiry($invitation);
        if ($invitation->status === ChamberInvitationStatus::Expired) {
            ApiAbort::with(__('chambers.invitation_expired'), 'invitation_expired', 410);
        }
        if (! $invitation->isPending() || $invitation->organization === null || $invitation->organization->status !== OrganizationStatus::Active) {
            ApiAbort::with(__('chambers.invitation_not_pending'), 'invitation_not_pending', 409);
        }
    }

    private function settleExpiry(ChamberInvitation $invitation): void
    {
        if ($invitation->isPending() && $invitation->expires_at->isPast()) {
            $this->markExpired($invitation);
        }
    }

    private function markExpired(ChamberInvitation $invitation): void
    {
        $invitation->forceFill(['status' => ChamberInvitationStatus::Expired])->save();
        if ($invitation->organization !== null) {
            $this->audit->log($invitation->organization, ChamberActivityType::InvitationExpired, null, null,
                ['type' => 'invitation', 'uuid' => $invitation->uuid, 'label' => $invitation->maskedContact()], ['role' => $invitation->role->value]);
            $this->statistics->refresh($invitation->organization);
        }
    }

    private function notifyInviter(ChamberInvitation $invitation, Organization $organization, string $kind, User $invitee): void
    {
        $inviter = $invitation->inviter;
        if ($inviter !== null && $organization->activeMembers()->where('users.id', $inviter->id)->exists()) {
            $this->notices->send($inviter, $organization, $kind, ['name' => $invitee->name], "chamber-invitation:{$invitation->uuid}:{$kind}");
        }
    }

    /** Verified mobile number or email of the user. */
    private function addressedTo(Builder $query, User $user): void
    {
        $query->whereRaw('1 = 0');
        if ($user->phone !== null && $user->phone_verified_at !== null) {
            $query->orWhere(fn (Builder $q) => $q->where('contact_type', 'phone')->where('contact', $user->phone));
        }
        if ($user->email !== null && $user->email_verified_at !== null) {
            $query->orWhere(fn (Builder $q) => $q->where('contact_type', 'email')->where('contact', mb_strtolower($user->email)));
        }
    }

    /**
     * Accounts the contact points to (verified phone or email).
     *
     * @param  array{type: string, value: string}  $contact
     * @return Builder<User>
     */
    private function matchingUsers(array $contact): Builder
    {
        return User::query()->when(
            $contact['type'] === 'phone',
            fn (Builder $q) => $q->where('users.phone', $contact['value'])->whereNotNull('users.phone_verified_at'),
            fn (Builder $q) => $q->whereRaw('LOWER(users.email) = ?', [$contact['value']])->whereNotNull('users.email_verified_at'),
        );
    }
}

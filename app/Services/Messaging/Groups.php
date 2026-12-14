<?php

namespace App\Services\Messaging;

use App\Enums\ConversationRequestStatus;
use App\Enums\ConversationRequestType;
use App\Enums\ConversationRole;
use App\Enums\ConversationType;
use App\Enums\GroupPosting;
use App\Enums\GroupVisibility;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Enums\RestrictionKind;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\ConversationRequest;
use App\Models\Organization;
use App\Models\User;
use App\Services\Moderation\Restrictions;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Group conversations (Phase 14): advocates only; owner / admin / member roles; public groups can be
 * found and joined (with approval when the group asks for it), private groups only by invitation.
 * A chamber group belongs to a chamber: only its active members can be in it, only the chamber's
 * owners and admins create one, and leaving the chamber removes the person from its groups.
 */
class Groups
{
    public function __construct(
        private readonly Contacts $contacts,
        private readonly Messages $messages,
        private readonly MessageFiles $files,
        private readonly Restrictions $restrictions,
        private readonly ChatNotices $notices,
        private readonly Realtime $realtime,
    ) {}

    /**
     * @param  array{name: string, description?: ?string, visibility: string, join_approval?: bool, posting?: string, chamber?: ?string, members?: array<int, string>}  $data
     */
    public function create(User $me, array $data): ConversationMember
    {
        if (! $this->contacts->isAdvocate($me)) {
            ApiAbort::with(__('chat.errors.advocates_only'), 'advocates_only', 403);
        }
        $this->restrictions->ensureAllowed($me, RestrictionKind::Messaging);
        $created = Conversation::query()->where('created_by', $me->id)->where('type', ConversationType::Group->value)
            ->where('created_at', '>=', now()->subDay())->count();
        if ($created >= (int) config('legalworkspace.messaging.daily_groups')) {
            ApiAbort::with(__('chat.errors.daily_limit'), 'chat_daily_limit', 429);
        }

        $chamber = null;
        if (! empty($data['chamber'])) {
            $chamber = $this->chamberOf($me, $data['chamber']);
            $role = $chamber->pivot?->role;
            if (! in_array($role, [MembershipRole::Owner->value, MembershipRole::Admin->value], true)) {
                ApiAbort::with(__('chat.errors.chamber_admins_only'), 'chamber_admin_required', 403);
            }
        }

        $member = DB::transaction(function () use ($me, $data, $chamber) {
            $conversation = Conversation::query()->create([
                'type' => ConversationType::Group,
                'name' => $data['name'],
                'name_key' => mb_strtolower($data['name']),
                'description' => $data['description'] ?? null,
                // A chamber group is always private.
                'visibility' => $chamber !== null ? GroupVisibility::PrivateGroup : GroupVisibility::from($data['visibility']),
                'join_approval' => $data['join_approval'] ?? true,
                'posting' => GroupPosting::from($data['posting'] ?? 'everyone'),
                'organization_id' => $chamber?->id,
                'created_by' => $me->id,
            ]);
            $member = $conversation->members()->create(['user_id' => $me->id, 'role' => ConversationRole::Owner, 'joined_at' => now()]);

            return $member;
        });
        $conversation = $member->conversation;
        $this->messages->system($conversation, 'group_created', ['name' => $me->name], $me);
        if (! empty($data['members'])) {
            $this->invite($me, $conversation, $member, $data['members']);
        }

        return $member->refresh();
    }

    /** @param  array{name?: string, description?: ?string, visibility?: string, join_approval?: bool, posting?: string}  $data */
    public function update(User $me, Conversation $group, ConversationMember $member, array $data): Conversation
    {
        $this->ensureAdmin($group, $member);
        if (isset($data['name'])) {
            $data['name_key'] = mb_strtolower($data['name']);
        }
        if (isset($data['visibility'])) {
            $data['visibility'] = $group->organization_id !== null ? GroupVisibility::PrivateGroup : GroupVisibility::from($data['visibility']);
        }
        if (isset($data['posting'])) {
            $data['posting'] = GroupPosting::from($data['posting']);
        }
        $group->forceFill($data)->save();
        if (isset($data['name'])) {
            $this->messages->system($group, 'group_renamed', ['name' => $me->name, 'title' => $group->name], $me);
        }

        return $group;
    }

    public function setPhoto(Conversation $group, ConversationMember $member, UploadedFile $file): Conversation
    {
        $this->ensureAdmin($group, $member);
        $stored = $this->files->store($file, 'groups/'.$group->uuid);
        $old = [$group->photo_disk, $group->photo_path];
        $group->forceFill(['photo_disk' => $stored['disk'], 'photo_path' => $stored['path'], 'photo_mime' => $stored['mime_type'], 'photo_updated_at' => now()])->save();
        $this->files->delete(...$old);

        return $group;
    }

    public function removePhoto(Conversation $group, ConversationMember $member): Conversation
    {
        $this->ensureAdmin($group, $member);
        $this->files->delete($group->photo_disk, $group->photo_path);
        $group->forceFill(['photo_disk' => null, 'photo_path' => null, 'photo_mime' => null, 'photo_updated_at' => now()])->save();

        return $group;
    }

    /** @return Builder<Conversation> public, open groups (and the user's own) */
    public function discover(User $me, ?string $search): Builder
    {
        return Conversation::query()->where('type', ConversationType::Group->value)
            ->where('status', 'active')->where('visibility', GroupVisibility::PublicGroup->value)
            ->when($search !== null && trim($search) !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name_key', 'like', '%'.addcslashes(mb_strtolower(trim($search)), '%_\\').'%')
                ->orWhereRaw('LOWER(description) LIKE ?', ['%'.addcslashes(mb_strtolower(trim($search)), '%_\\').'%'])))
            ->orderByDesc('last_message_at')->orderByDesc('id');
    }

    /** A group the user may see: a member, invited, or a public active group. */
    public function visibleGroup(User $me, string $uuid): Conversation
    {
        $group = Conversation::query()->where('uuid', $uuid)->where('type', ConversationType::Group->value)->first();
        $visible = $group !== null && (
            ($group->visibility === GroupVisibility::PublicGroup && $group->status === 'active')
            || $group->activeMembers()->where('user_id', $me->id)->exists()
            || ConversationRequest::query()->where('conversation_id', $group->id)->where('user_id', $me->id)->where('status', 'pending')->exists()
        );
        if (! $visible) {
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }

        return $group;
    }

    /** Joins a public group, or asks to when it needs approval. @return string joined | requested */
    public function join(User $me, Conversation $group, ?string $message): string
    {
        if (! $this->contacts->isAdvocate($me) || $group->visibility !== GroupVisibility::PublicGroup || $group->isClosed()) {
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }
        $this->restrictions->ensureAllowed($me, RestrictionKind::Messaging);
        if ($group->activeMembers()->where('user_id', $me->id)->exists()) {
            return 'joined';
        }
        $invited = $this->openRequest($group, $me, ConversationRequestType::Invite);
        if (! $group->join_approval || $invited !== null) {
            $invited?->forceFill(['status' => ConversationRequestStatus::Accepted, 'decided_at' => now(), 'decided_by' => $me->id, 'open_key' => null])->save();
            $this->addMember($group, $me, $me);

            return 'joined';
        }
        if ($this->openRequest($group, $me, ConversationRequestType::Join) === null) {
            $request = $group->hasMany(ConversationRequest::class)->create([
                'user_id' => $me->id, 'type' => ConversationRequestType::Join, 'requested_by' => $me->id,
                'message' => $message !== null ? mb_substr(trim($message), 0, 300) : null, 'open_key' => $group->id.':'.$me->id,
            ]);
            $group->activeMembers()->whereIn('role', [ConversationRole::Owner->value, ConversationRole::Admin->value])->with('user')->get()
                ->each(fn (ConversationMember $admin) => $this->notices->community($admin->user, 'community.group_join_request',
                    ['name' => $me->name, 'group' => (string) $group->name], 'group-join:'.$request->id, ['type' => 'group', 'group' => $group->uuid]));
        }

        return 'requested';
    }

    /** @param  array<int, string>  $userUuids */
    public function invite(User $me, Conversation $group, ConversationMember $member, array $userUuids): int
    {
        $this->ensureAdmin($group, $member);
        $count = 0;
        foreach (User::query()->whereIn('uuid', array_unique($userUuids))->get() as $user) {
            if ($group->activeMembers()->where('user_id', $user->id)->exists() || $this->openRequest($group, $user, ConversationRequestType::Invite) !== null) {
                continue;
            }
            if ($group->organization_id !== null) {
                // Chamber colleagues are added directly; nobody from outside the chamber can be.
                if (! $this->inChamber($user, $group->organization_id)) {
                    ApiAbort::with(__('chat.errors.chamber_members_only'), 'chamber_members_only', 422);
                }
                $this->addMember($group, $user, $me);
                $count++;

                continue;
            }
            if (! $this->contacts->isAdvocate($user) || ! $this->contacts->canMessage($me, $user)) {
                ApiAbort::with(__('chat.errors.invite_not_allowed'), 'invite_not_allowed', 422);
            }
            $joinRequest = $this->openRequest($group, $user, ConversationRequestType::Join);
            if ($joinRequest !== null) {
                $this->decide($me, $group, $member, $joinRequest, true);
                $count++;

                continue;
            }
            $request = $group->hasMany(ConversationRequest::class)->create([
                'user_id' => $user->id, 'type' => ConversationRequestType::Invite, 'requested_by' => $me->id, 'open_key' => $group->id.':'.$user->id,
            ]);
            $this->notices->community($user, 'community.group_invitation', ['name' => $me->name, 'group' => (string) $group->name],
                'group-invite:'.$request->id, ['type' => 'group_invitation', 'group' => $group->uuid]);
            $this->realtime->user($user, 'group.invitation', ['group' => $group->uuid]);
            $count++;
        }

        return $count;
    }

    /** The user's answer to an invitation. */
    public function answerInvitation(User $me, ConversationRequest $request, bool $accept): void
    {
        if ($request->user_id !== $me->id || $request->type !== ConversationRequestType::Invite || $request->status !== ConversationRequestStatus::Pending) {
            throw (new ModelNotFoundException)->setModel(ConversationRequest::class);
        }
        $group = $request->conversation;
        if ($accept) {
            $this->restrictions->ensureAllowed($me, RestrictionKind::Messaging);
            if ($group->isClosed()) {
                ApiAbort::with(__('chat.errors.closed'), 'conversation_closed', 423);
            }
        }
        $request->forceFill(['status' => $accept ? ConversationRequestStatus::Accepted : ConversationRequestStatus::Declined,
            'decided_at' => now(), 'decided_by' => $me->id, 'open_key' => null])->save();
        if ($accept) {
            $this->addMember($group, $me, $request->requester ?? $me);
        }
    }

    public function decide(User $me, Conversation $group, ConversationMember $member, ConversationRequest $request, bool $approve): void
    {
        $this->ensureAdmin($group, $member);
        if ($request->conversation_id !== $group->id || $request->type !== ConversationRequestType::Join || $request->status !== ConversationRequestStatus::Pending) {
            throw (new ModelNotFoundException)->setModel(ConversationRequest::class);
        }
        $request->forceFill(['status' => $approve ? ConversationRequestStatus::Accepted : ConversationRequestStatus::Declined,
            'decided_at' => now(), 'decided_by' => $me->id, 'open_key' => null])->save();
        if ($approve) {
            $this->addMember($group, $request->user, $me);
            $this->notices->community($request->user, 'community.group_request_approved', ['group' => (string) $group->name],
                'group-approved:'.$request->id, ['type' => 'group', 'group' => $group->uuid]);
        }
    }

    public function setRole(User $me, Conversation $group, ConversationMember $member, ConversationMember $target, ConversationRole $role): void
    {
        if ($member->role !== ConversationRole::Owner) {
            ApiAbort::with(__('chat.errors.owner_only'), 'group_owner_required', 403);
        }
        if ($target->role === ConversationRole::Owner || $role === ConversationRole::Owner) {
            ApiAbort::with(__('chat.errors.use_transfer'), 'use_transfer', 422);
        }
        $target->forceFill(['role' => $role])->save();
        $this->messages->system($group, $role === ConversationRole::Admin ? 'admin_added' : 'admin_removed', ['name' => $target->user->name], $me);
    }

    public function remove(User $me, Conversation $group, ConversationMember $member, ConversationMember $target): void
    {
        $this->ensureAdmin($group, $member);
        if ($target->role === ConversationRole::Owner || ($target->role === ConversationRole::Admin && $member->role !== ConversationRole::Owner)) {
            ApiAbort::with(__('chat.errors.cannot_remove'), 'cannot_remove_member', 403);
        }
        $target->forceFill(['left_at' => now(), 'removed_by' => $me->id, 'unread_count' => 0])->save();
        $this->messages->system($group, 'member_removed', ['name' => $target->user->name], $me);
        $this->realtime->user($target->user, 'inbox.updated', ['conversation' => $group->uuid, 'removed' => true]);
    }

    public function leave(User $me, Conversation $group, ConversationMember $member): void
    {
        if ($member->role === ConversationRole::Owner && $group->activeMembers()->where('user_id', '!=', $me->id)->exists()) {
            ApiAbort::with(__('chat.errors.owner_must_transfer'), 'owner_must_transfer', 409);
        }
        $member->forceFill(['left_at' => now(), 'unread_count' => 0])->save();
        $this->messages->system($group, 'member_left', ['name' => $me->name]);
    }

    public function transfer(User $me, Conversation $group, ConversationMember $member, ConversationMember $target): void
    {
        if ($member->role !== ConversationRole::Owner) {
            ApiAbort::with(__('chat.errors.owner_only'), 'group_owner_required', 403);
        }
        if ($target->id === $member->id) {
            ApiAbort::with(__('chat.errors.use_transfer'), 'use_transfer', 422);
        }
        DB::transaction(function () use ($member, $target) {
            $member->forceFill(['role' => ConversationRole::Admin])->save();
            $target->forceFill(['role' => ConversationRole::Owner])->save();
        });
        $this->messages->system($group, 'owner_changed', ['name' => $target->user->name], $me);
    }

    /** Called when someone leaves or is removed from a chamber: they leave its groups. */
    public function chamberMemberLeft(Organization $chamber, User $user): void
    {
        ConversationMember::query()->where('user_id', $user->id)->whereNull('left_at')
            ->whereIn('conversation_id', Conversation::query()->select('id')->where('organization_id', $chamber->id)->where('type', ConversationType::Group->value))
            ->with('conversation')->get()
            ->each(function (ConversationMember $member) use ($user) {
                $group = $member->conversation;
                $member->forceFill(['left_at' => now(), 'unread_count' => 0])->save();
                if ($member->role === ConversationRole::Owner) {
                    // The chamber keeps the group: its longest-standing remaining member becomes owner.
                    $group->activeMembers()->orderBy('joined_at')->first()?->forceFill(['role' => ConversationRole::Owner])->save();
                }
                $this->messages->system($group, 'member_left', ['name' => $user->name]);
            });
        ConversationRequest::query()->where('user_id', $user->id)->where('status', 'pending')
            ->whereIn('conversation_id', Conversation::query()->select('id')->where('organization_id', $chamber->id))
            ->update(['status' => ConversationRequestStatus::Cancelled->value, 'open_key' => null, 'decided_at' => now()]);
    }

    public function ensureAdmin(Conversation $group, ConversationMember $member): void
    {
        if (! $group->isGroup()) {
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }
        if (! $member->isAdmin()) {
            ApiAbort::with(__('chat.errors.admins_only'), 'group_admin_required', 403);
        }
        if ($group->isClosed()) {
            ApiAbort::with(__('chat.errors.closed'), 'conversation_closed', 423);
        }
    }

    private function addMember(Conversation $group, User $user, User $by): void
    {
        if ($group->activeMembers()->count() >= (int) config('legalworkspace.messaging.group_max_members')) {
            ApiAbort::with(__('chat.errors.group_full'), 'group_full', 422);
        }
        $existing = $group->members()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            $existing->forceFill(['left_at' => null, 'removed_by' => null, 'role' => ConversationRole::Member, 'joined_at' => now(),
                'last_read_message_id' => $group->last_message_id, 'unread_count' => 0])->save();
        } else {
            $group->members()->create(['user_id' => $user->id, 'role' => ConversationRole::Member, 'joined_at' => now(),
                'last_read_message_id' => $group->last_message_id]);
        }
        $this->messages->system($group, $by->id === $user->id ? 'member_joined' : 'member_added', ['name' => $user->name, 'by' => $by->name]);
        $this->realtime->user($user, 'inbox.updated', ['conversation' => $group->uuid]);
    }

    private function openRequest(Conversation $group, User $user, ConversationRequestType $type): ?ConversationRequest
    {
        return ConversationRequest::query()->where('conversation_id', $group->id)->where('user_id', $user->id)
            ->where('type', $type->value)->where('status', ConversationRequestStatus::Pending->value)->first();
    }

    private function chamberOf(User $me, string $uuid): Organization
    {
        $chamber = $me->organizations()->where('organizations.uuid', $uuid)->where('organizations.type', 'chamber')
            ->wherePivot('status', MembershipStatus::Active->value)->first();
        if ($chamber === null) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }

        return $chamber;
    }

    private function inChamber(User $user, int $organizationId): bool
    {
        return DB::table('organization_user')->where('organization_id', $organizationId)->where('user_id', $user->id)
            ->where('status', MembershipStatus::Active->value)->exists();
    }
}

<?php

namespace App\Services\Messaging;

use App\Enums\ConversationType;
use App\Enums\MembershipRole;
use App\Enums\MembershipStatus;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\LegalCase;
use App\Models\Message;
use App\Models\User;
use App\Services\Practice\ClientPortalAccess;
use App\Services\Practice\PracticeAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Every conversation, message and file lookup goes through here (Phase 14). A person reaches a
 * conversation only as an active member; a case thread is re-checked against the case on every
 * access (losing the case = losing the thread). Out of scope = 404, never a hint that it exists.
 */
class ConversationAccess
{
    public function __construct(
        private readonly PracticeAccess $practice,
        private readonly ClientPortalAccess $portal,
        private readonly Contacts $contacts,
    ) {}

    /** @return Builder<ConversationMember> the user's active memberships */
    public function memberships(User $user): Builder
    {
        return ConversationMember::query()->where('conversation_members.user_id', $user->id)->whereNull('conversation_members.left_at');
    }

    /**
     * @return array{0: Conversation, 1: ConversationMember}
     *
     * @throws ModelNotFoundException
     */
    public function find(User $user, string $uuid): array
    {
        $member = $this->memberships($user)
            ->whereHas('conversation', fn ($q) => $q->where('uuid', $uuid))
            ->with('conversation')->first();
        if ($member === null) {
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }
        $conversation = $member->conversation;

        if ($conversation->type === ConversationType::Case && ! $this->caseAllowed($user, $conversation->legalCase)) {
            $member->forceFill(['left_at' => now()])->save();
            throw (new ModelNotFoundException)->setModel(Conversation::class);
        }

        return [$conversation, $member];
    }

    /**
     * A message in a conversation the user can open.
     *
     * @return array{0: Message, 1: Conversation, 2: ConversationMember}
     */
    public function findMessage(User $user, string $uuid): array
    {
        $message = Message::query()->where('uuid', $uuid)->first();
        if ($message === null) {
            throw (new ModelNotFoundException)->setModel(Message::class);
        }
        [$conversation, $member] = $this->find($user, $message->conversation->uuid);

        return [$message, $conversation, $member];
    }

    /** Broadcast channel check: the same rule as the API. */
    public function canListen(User $user, string $uuid): bool
    {
        try {
            $this->find($user, $uuid);

            return true;
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    /**
     * Phase 15: the same rule as caseAllowed(), in SQL, for lists that cannot re-check row by row
     * (universal search, the dashboard messages widget): a case thread stays only while the user
     * may still open its case. The query must have `conversations` joined.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public function whereCaseThreadsAllowed(Builder $query, User $user): void
    {
        $query->where(function (Builder $q) use ($user) {
            $q->where('conversations.type', '!=', ConversationType::Case->value);
            if ($this->contacts->isClient($user)) {
                $q->orWhereIn('conversations.case_id', $this->portal->cases($user)->select('cases.id'));

                return;
            }
            foreach ($this->practice->activeMemberships($user)->get() as $organization) {
                $context = $this->practice->contextFor($user, $organization);
                $q->orWhereIn('conversations.case_id', $this->practice->cases($context)->select('cases.id'));
            }
        });
    }

    public function caseAllowed(User $user, ?LegalCase $case): bool
    {
        if ($case === null) {
            return false;
        }
        if ($this->contacts->isClient($user)) {
            return $this->portal->cases($user)->whereKey($case->id)->exists();
        }

        $organization = $this->practice->activeMemberships($user)->where('organizations.id', $case->organization_id)->first();
        if ($organization === null) {
            return false;
        }

        return $this->practice->cases($this->practice->contextFor($user, $organization))->whereKey($case->id)->exists();
    }

    /**
     * Who belongs in a case thread: the responsible advocate, the case team, the practice's
     * owners and admins, and the case's clients with a portal account.
     *
     * @return Collection<int, int> user ids
     */
    public function caseParticipants(LegalCase $case): Collection
    {
        $ids = collect([$case->advocate_id])
            ->merge(DB::table('case_members')->where('case_id', $case->id)->pluck('user_id'))
            ->merge(DB::table('organization_user')->where('organization_id', $case->organization_id)
                ->where('status', MembershipStatus::Active->value)
                ->whereIn('role', [MembershipRole::Owner->value, MembershipRole::Admin->value])->pluck('user_id'))
            ->merge(Contacts::clientUserIds(DB::table('case_client')->where('case_id', $case->id)->pluck('client_id')));

        $active = User::query()->whereIn('id', $ids->filter()->unique())->where('status', 'active')->pluck('id');

        return $active->filter(fn (int $id) => $this->caseAllowed(User::query()->find($id), $case))->values();
    }
}

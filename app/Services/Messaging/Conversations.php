<?php

namespace App\Services\Messaging;

use App\Enums\ConversationRole;
use App\Enums\ConversationType;
use App\Enums\RestrictionKind;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\LegalCase;
use App\Models\User;
use App\Services\Moderation\Restrictions;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Opening conversations and a person's own settings for them (Phase 14). A direct conversation is
 * one per pair of people (`pair_key`), a case thread one per case; both are opened, never
 * duplicated. Members of a case thread follow the case (synced when it is opened or written to).
 */
class Conversations
{
    public function __construct(
        private readonly Contacts $contacts,
        private readonly ConversationAccess $access,
        private readonly Restrictions $restrictions,
    ) {}

    public function direct(User $me, User $other): ConversationMember
    {
        $key = 'direct:'.Conversation::directKey($me->id, $other->id);
        $existing = Conversation::query()->where('pair_key', $key)->first();
        if ($existing !== null) {
            $member = $existing->members()->where('user_id', $me->id)->first();
            if ($member !== null && $member->left_at === null) {
                return $member;
            }
        }

        if (! $this->contacts->canMessage($me, $other)) {
            ApiAbort::with(__('chat.errors.not_allowed'), 'messaging_not_allowed', 403);
        }
        $this->restrictions->ensureAllowed($me, RestrictionKind::Messaging);
        $this->ensureDailyLimit($me);

        try {
            return DB::transaction(function () use ($key, $me, $other) {
                $conversation = Conversation::query()->create(['type' => ConversationType::Direct, 'pair_key' => $key, 'created_by' => $me->id]);
                foreach ([$me, $other] as $user) {
                    $conversation->members()->create(['user_id' => $user->id, 'role' => ConversationRole::Member, 'joined_at' => now()]);
                }

                return $conversation->members()->where('user_id', $me->id)->firstOrFail();
            });
        } catch (UniqueConstraintViolationException) {
            // Opened at the same moment from the other side: use that one.
            return Conversation::query()->where('pair_key', $key)->firstOrFail()->members()->where('user_id', $me->id)->firstOrFail();
        }
    }

    /** The case thread (created on first use); the caller has already checked the case. */
    public function forCase(User $me, LegalCase $case): ConversationMember
    {
        $key = 'case:'.$case->id;
        $conversation = Conversation::query()->where('pair_key', $key)->first();
        if ($conversation === null) {
            try {
                $conversation = Conversation::query()->create(['type' => ConversationType::Case, 'pair_key' => $key, 'case_id' => $case->id, 'created_by' => $me->id]);
            } catch (UniqueConstraintViolationException) {
                $conversation = Conversation::query()->where('pair_key', $key)->firstOrFail();
            }
        }
        $this->syncCase($conversation);

        return $conversation->members()->where('user_id', $me->id)->whereNull('left_at')->firstOrFail();
    }

    /** Adds the people who can now open the case and closes the thread for those who no longer can. */
    public function syncCase(Conversation $conversation): void
    {
        if ($conversation->type !== ConversationType::Case || $conversation->legalCase === null) {
            return;
        }
        $participants = $this->access->caseParticipants($conversation->legalCase);
        $existing = $conversation->members()->get()->keyBy('user_id');

        foreach ($participants as $userId) {
            $member = $existing->get($userId);
            if ($member === null) {
                $conversation->members()->create(['user_id' => $userId, 'role' => ConversationRole::Member, 'joined_at' => now(),
                    'last_read_message_id' => $conversation->last_message_id]);
            } elseif ($member->left_at !== null) {
                $member->forceFill(['left_at' => null, 'joined_at' => now()])->save();
            }
        }
        $conversation->members()->whereNull('left_at')->whereNotIn('user_id', $participants)->update(['left_at' => now()]);
    }

    /**
     * The inbox: the user's active memberships with their conversations.
     *
     * @return Builder<ConversationMember>
     */
    public function inbox(User $me, string $filter, ?string $search): Builder
    {
        $query = $this->access->memberships($me)
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->select('conversation_members.*')
            ->with(['conversation.lastMessage.sender', 'conversation.lastMessage.attachments', 'conversation.legalCase', 'conversation.organization']);

        match ($filter) {
            'archived' => $query->whereNotNull('conversation_members.archived_at'),
            'unread' => $query->whereNull('conversation_members.archived_at')->where('conversation_members.unread_count', '>', 0),
            'direct', 'case', 'group' => $query->whereNull('conversation_members.archived_at')->where('conversations.type', $filter),
            default => $query->whereNull('conversation_members.archived_at'),
        };

        if ($search !== null && trim($search) !== '') {
            $like = '%'.addcslashes(mb_strtolower(trim($search)), '%_\\').'%';
            $query->where(function (Builder $q) use ($like, $me) {
                $q->whereRaw('LOWER(conversations.name) LIKE ?', [$like])
                    ->orWhereIn('conversations.case_id', fn ($sub) => $sub->select('id')->from('cases')
                        ->whereRaw('LOWER(title) LIKE ?', [$like])->orWhereRaw('LOWER(case_number) LIKE ?', [$like]))
                    ->orWhereIn('conversations.id', fn ($sub) => $sub->select('conversation_members.conversation_id')->from('conversation_members')
                        ->join('users', 'users.id', '=', 'conversation_members.user_id')
                        ->where('users.id', '!=', $me->id)->whereRaw('LOWER(users.name) LIKE ?', [$like]));
            });
        }

        return $query
            ->orderByRaw('CASE WHEN conversation_members.pinned_at IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('conversation_members.pinned_at')
            ->orderByRaw('COALESCE(conversations.last_message_at, conversations.created_at) DESC')
            ->orderByDesc('conversations.id');
    }

    /** @param  array{pinned?: bool, archived?: bool, mute?: ?string}  $changes  mute: 8h | 1w | always | null */
    public function settings(ConversationMember $member, array $changes): ConversationMember
    {
        if (array_key_exists('pinned', $changes)) {
            $member->pinned_at = $changes['pinned'] ? ($member->pinned_at ?? now()) : null;
        }
        if (array_key_exists('archived', $changes)) {
            $member->archived_at = $changes['archived'] ? ($member->archived_at ?? now()) : null;
        }
        if (array_key_exists('mute', $changes)) {
            $member->muted_until = match ($changes['mute']) {
                '8h' => now()->addHours(8),
                '1w' => now()->addWeek(),
                'always' => now()->addYears(100),
                default => null,
            };
        }
        $member->save();

        return $member;
    }

    /** Unread totals for the badge. @return array{conversations: int, messages: int} */
    public function unread(User $me): array
    {
        $rows = $this->access->memberships($me)->whereNull('archived_at')->where('unread_count', '>', 0);

        return ['conversations' => (clone $rows)->count(), 'messages' => (int) (clone $rows)->sum('unread_count')];
    }

    private function ensureDailyLimit(User $me): void
    {
        $count = Conversation::query()->where('created_by', $me->id)->where('type', ConversationType::Direct->value)
            ->where('created_at', '>=', now()->subDay())->count();
        if ($count >= (int) config('legalworkspace.messaging.daily_new_conversations')) {
            ApiAbort::with(__('chat.errors.daily_limit'), 'chat_daily_limit', 429);
        }
    }
}

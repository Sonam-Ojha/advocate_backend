<?php

namespace App\Services\Dashboard;

use App\Models\ConversationMember;
use App\Models\User;
use App\Services\Messaging\ChatPayloads;
use App\Services\Messaging\ConversationAccess;

/**
 * Dashboard messages widget (Phase 15), advocates and clients: unread messages in the inbox and
 * the latest conversations' names. Never a message text. Conversations come only from the
 * person's active memberships (ConversationAccess), case threads only while the case is in scope.
 */
class MessagesWidget
{
    public const LIMIT = 5;

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly ChatPayloads $payloads,
    ) {}

    /** @return array{unread_total: int, conversations: array<int, array{uuid: string, title: string, type: string, unread: int}>} */
    public function data(User $user): array
    {
        // Same figure as the chat badge (GET /chat/unread "messages"): not archived.
        $unread = (int) $this->access->memberships($user)->whereNull('conversation_members.archived_at')->sum('conversation_members.unread_count');

        $query = $this->access->memberships($user)
            ->join('conversations', 'conversations.id', '=', 'conversation_members.conversation_id')
            ->select('conversation_members.*')
            ->whereNull('conversation_members.archived_at')
            ->with('conversation.legalCase');
        $this->access->whereCaseThreadsAllowed($query, $user);
        $members = $query
            ->orderByRaw('COALESCE(conversations.last_message_at, conversations.created_at) DESC')
            ->orderByDesc('conversations.id')
            ->limit(self::LIMIT)
            ->get();

        $titles = $this->payloads->titles($members->pluck('conversation'), $user);

        return [
            'unread_total' => $unread,
            'conversations' => $members->map(fn (ConversationMember $member) => [
                'uuid' => $member->conversation->uuid,
                'title' => $titles[$member->conversation_id],
                'type' => $member->conversation->type->value,
                'unread' => (int) $member->unread_count,
            ])->values()->all(),
        ];
    }
}

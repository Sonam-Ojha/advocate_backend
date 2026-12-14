<?php

namespace App\Services\Messaging;

use App\Enums\NotificationCategory;
use App\Enums\NotificationChannel;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\Message;
use App\Models\User;
use App\Services\Notifications\NotificationMessage;
use App\Services\Notifications\Notifier;

/**
 * Chat and community notifications (Phase 14) through the Notifier. A new chat message is a push
 * notification only (the chat has its own unread counts), naming the sender or the group and
 * **never containing the message text**; muted conversations send nothing. Group and community
 * events (invitations, join requests, comments, replies, follows, moderation) use category
 * `community` on the reader's own channels.
 */
class ChatNotices
{
    public function __construct(private readonly Notifier $notifier) {}

    public function newMessage(Message $message, Conversation $conversation, User $sender): void
    {
        $kind = $conversation->isGroup() ? 'messages.new_group' : ($conversation->legalCase !== null ? 'messages.new_case' : 'messages.new_direct');
        $params = ['name' => $sender->name, 'group' => (string) $conversation->name, 'case' => (string) $conversation->legalCase?->title];

        $conversation->activeMembers()->with('user')->get()
            ->reject(fn (ConversationMember $m) => $m->user_id === $sender->id || $m->isMuted() || $m->user === null || ! $m->user->isActive())
            ->each(fn (ConversationMember $m) => $this->notifier->send($m->user, new NotificationMessage(
                NotificationCategory::Messages, $kind, $params, 'msg:'.$message->id,
                ['type' => 'chat', 'conversation' => $conversation->uuid], onlyChannels: [NotificationChannel::Push],
            )));
    }

    /**
     * @param  array<string, string>  $params
     * @param  array<string, string>  $data
     */
    public function community(User $to, string $kind, array $params, string $eventKey, array $data = []): void
    {
        if (! $to->isActive()) {
            return;
        }
        $this->notifier->send($to, new NotificationMessage(NotificationCategory::Community, $kind, $params, $eventKey, $data));
    }
}

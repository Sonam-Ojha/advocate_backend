<?php

namespace App\Services\Messaging;

use App\Enums\ConversationType;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * API shapes of the chat (Phase 14). Never includes database ids, storage paths, phone numbers or
 * email addresses. Message payloads are the same for every reader (so they can be broadcast) except
 * `status`, which only the sender gets.
 */
class ChatPayloads
{
    public function __construct(
        private readonly Presence $presence,
        private readonly Contacts $contacts,
    ) {}

    /** @return array<string, mixed> */
    public function person(User $user, ?User $viewer = null, bool $presence = false): array
    {
        return [
            'uuid' => $user->uuid,
            'name' => $user->name,
            'initials' => $this->initials($user->name),
            'role' => $this->contacts->isAdvocate($user) ? 'advocate' : ($this->contacts->isClient($user) ? 'client' : 'other'),
            'presence' => $presence && $viewer !== null ? $this->presence->visibleTo($viewer, $user) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function conversation(ConversationMember $member, User $viewer, ?Collection $others = null): array
    {
        $conversation = $member->conversation;
        $other = null;
        if ($conversation->type === ConversationType::Direct) {
            $otherMember = ($others ?? $conversation->activeMembers()->with('user')->get())->firstWhere('user_id', '!=', $viewer->id);
            $other = $otherMember?->user;
        }
        $case = $conversation->type === ConversationType::Case ? $conversation->legalCase : null;
        $last = $conversation->lastMessage;

        return [
            'uuid' => $conversation->uuid,
            'type' => $conversation->type->value,
            'title' => match ($conversation->type) {
                ConversationType::Direct => $other?->name ?? __('chat.unknown_person'),
                ConversationType::Case => $case?->title ?? __('chat.case_thread'),
                ConversationType::Group => (string) $conversation->name,
            },
            'initials' => $this->initials(match ($conversation->type) {
                ConversationType::Direct => $other?->name ?? '?',
                ConversationType::Case => $case?->title ?? '?',
                ConversationType::Group => (string) $conversation->name,
            }),
            'other' => $other !== null ? $this->person($other, $viewer, true) : null,
            'case' => $case !== null ? ['uuid' => $case->uuid, 'title' => $case->title, 'case_number' => $case->case_number] : null,
            'group' => $conversation->isGroup() ? $this->groupSummary($conversation, $member) : null,
            'unread_count' => $member->unread_count,
            'muted' => $member->isMuted(),
            'muted_until' => $member->muted_until?->toIso8601String(),
            'archived' => $member->archived_at !== null,
            'pinned' => $member->pinned_at !== null,
            'last_message' => $last !== null ? $this->preview($last, $viewer) : null,
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'closed' => $conversation->isClosed(),
            'created_at' => $conversation->created_at?->toIso8601String(),
        ];
    }

    /**
     * Phase 15: titles of many conversations at once (one query for the other people of the direct
     * conversations), for the dashboard messages widget and search. Same titles as conversation().
     *
     * @param  Collection<int, Conversation>  $conversations  with legalCase loaded
     * @return array<int, string> conversation id → title
     */
    public function titles(Collection $conversations, User $viewer): array
    {
        $direct = $conversations->filter(fn (Conversation $c) => $c->type === ConversationType::Direct)->pluck('id');
        $others = $direct->isEmpty() ? collect() : ConversationMember::query()
            ->whereIn('conversation_id', $direct->all())->where('user_id', '!=', $viewer->id)->whereNull('left_at')
            ->with('user')->orderBy('id')->get()->groupBy('conversation_id');

        $titles = [];
        foreach ($conversations as $conversation) {
            $titles[$conversation->id] = match ($conversation->type) {
                ConversationType::Direct => $others->get($conversation->id)?->first()?->user?->name ?? __('chat.unknown_person'),
                ConversationType::Case => $conversation->legalCase?->title ?? __('chat.case_thread'),
                ConversationType::Group => (string) $conversation->name,
            };
        }

        return $titles;
    }

    /** @return array<string, mixed> */
    public function groupSummary(Conversation $conversation, ?ConversationMember $member): array
    {
        return [
            'visibility' => $conversation->visibility?->value,
            'posting' => $conversation->posting?->value,
            'join_approval' => (bool) $conversation->join_approval,
            'description' => $conversation->description,
            'my_role' => $member?->left_at === null ? $member?->role->value : null,
            'member_count' => $conversation->activeMembers()->count(),
            'has_photo' => $conversation->photo_path !== null,
            'photo_version' => $conversation->photo_updated_at?->getTimestamp(),
            'chamber' => $conversation->organization !== null ? ['uuid' => $conversation->organization->uuid, 'name' => $conversation->organization->name] : null,
            'status' => $conversation->status,
        ];
    }

    /** @return array<string, mixed> */
    public function preview(Message $message, User $viewer): array
    {
        return [
            'uuid' => $message->uuid,
            'type' => $message->type->value,
            'text' => $message->isDeleted() ? null : Str::limit((string) $message->body, 120),
            'deleted' => $message->isDeleted(),
            'mine' => $message->sender_id === $viewer->id,
            'sender_name' => $message->sender?->name,
            'attachment_kind' => $message->isDeleted() ? null : $message->attachments->first()?->kind,
            'system' => $message->type === MessageType::System ? ['kind' => $message->system_kind, 'params' => $message->properties ?? []] : null,
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array{read: ?int, delivered: ?int}|null  $receipts  what the other members have reached (sender only)
     * @return array<string, mixed>
     */
    public function message(Message $message, ?User $viewer = null, ?array $receipts = null): array
    {
        $deleted = $message->isDeleted();
        $reply = $message->replyTo;
        $mine = $viewer !== null && $message->sender_id === $viewer->id;

        return [
            'uuid' => $message->uuid,
            'client_message_id' => $mine ? $message->client_message_id : null,
            'type' => $message->type->value,
            'body' => $deleted ? null : $message->body,
            'deleted' => $deleted,
            'edited' => $message->edited_at !== null,
            'forwarded' => (bool) $message->forwarded,
            'announcement' => (bool) $message->is_announcement,
            'pinned' => $message->pinned_at !== null,
            'system' => $message->type === MessageType::System ? ['kind' => $message->system_kind, 'params' => $message->properties ?? []] : null,
            'sender' => $message->sender !== null ? $this->person($message->sender) : null,
            'reply_to' => $reply !== null ? [
                'uuid' => $reply->uuid,
                'sender_name' => $reply->sender?->name,
                'text' => $reply->isDeleted() ? null : Str::limit((string) $reply->body, 140),
                'deleted' => $reply->isDeleted(),
                'attachment_kind' => $reply->isDeleted() ? null : $reply->attachments->first()?->kind,
            ] : null,
            'attachments' => $deleted ? [] : $message->attachments->map(fn (MessageAttachment $a) => $this->attachment($a))->values()->all(),
            'reactions' => $deleted ? [] : $message->reactions->groupBy('emoji')->map(fn ($rows, $emoji) => [
                'emoji' => $emoji,
                'count' => $rows->count(),
                'users' => $rows->map(fn ($r) => $r->user?->uuid)->filter()->values()->all(),
            ])->values()->all(),
            'status' => $mine && $receipts !== null && $message->type !== MessageType::System ? $this->status($message, $receipts) : null,
            'created_at' => $message->created_at?->toIso8601String(),
            'edited_at' => $message->edited_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function attachment(MessageAttachment $attachment): array
    {
        return [
            'uuid' => $attachment->uuid,
            'kind' => $attachment->kind,
            'name' => $attachment->original_name,
            'extension' => $attachment->extension,
            'mime_type' => $attachment->mime_type,
            'size_bytes' => $attachment->size_bytes,
            'duration_seconds' => $attachment->duration_seconds,
        ];
    }

    /** @param  array{read: ?int, delivered: ?int}  $receipts */
    private function status(Message $message, array $receipts): string
    {
        if ($receipts['read'] !== null && $receipts['read'] >= $message->id) {
            return 'read';
        }

        return $receipts['delivered'] !== null && $receipts['delivered'] >= $message->id ? 'delivered' : 'sent';
    }

    public function initials(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = array_map(fn ($p) => mb_strtoupper(mb_substr($p, 0, 1)), array_slice(array_filter($parts), 0, 2));

        return implode('', $letters) ?: '?';
    }
}

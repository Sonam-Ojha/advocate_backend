<?php

namespace App\Services\Messaging;

use App\Enums\ConversationType;
use App\Enums\GroupPosting;
use App\Enums\MessageType;
use App\Enums\RestrictionKind;
use App\Models\Conversation;
use App\Models\ConversationMember;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\MessageReaction;
use App\Models\User;
use App\Services\Moderation\Restrictions;
use App\Support\Api\ApiAbort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Writing and reading messages (Phase 14). Text is stored as typed (control characters removed) and
 * always rendered as text by the clients. A retry with the same `client_message_id` returns the
 * stored message instead of a second one. Every change is broadcast after the commit.
 */
class Messages
{
    public const WITH = ['sender.roles', 'attachments', 'reactions.user', 'replyTo.sender', 'replyTo.attachments'];

    public function __construct(
        private readonly ConversationAccess $access,
        private readonly Conversations $conversations,
        private readonly Contacts $contacts,
        private readonly MessageFiles $files,
        private readonly Realtime $realtime,
        private readonly ChatPayloads $payloads,
        private readonly Presence $presence,
        private readonly Restrictions $restrictions,
    ) {}

    /** @return Collection<int, Message> oldest first */
    public function page(Conversation $conversation, ?string $before, ?string $after, int $limit): Collection
    {
        $query = $conversation->messages()->with(self::WITH);
        if ($after !== null) {
            $afterId = $this->idOf($conversation, $after);

            return $query->where('id', '>', $afterId)->orderBy('id')->limit($limit)->get();
        }
        if ($before !== null) {
            $query->where('id', '<', $this->idOf($conversation, $before));
        }

        return $query->orderByDesc('id')->limit($limit)->get()->reverse()->values();
    }

    /**
     * What the other members have reached, for the sender's ticks.
     *
     * @return array{read: ?int, delivered: ?int}
     */
    public function receipts(Conversation $conversation, User $viewer): array
    {
        $others = $conversation->activeMembers()->where('user_id', '!=', $viewer->id)->get();
        if ($others->isEmpty()) {
            return ['read' => null, 'delivered' => null];
        }
        $receiptsOn = $this->presence->readReceipts($viewer)
            && $others->every(fn (ConversationMember $m) => $this->presence->readReceipts($m->user));

        return [
            'read' => $receiptsOn ? (int) $others->min(fn ($m) => (int) $m->last_read_message_id) : null,
            'delivered' => (int) $others->min(fn ($m) => max((int) $m->last_delivered_message_id, (int) $m->last_read_message_id)),
        ];
    }

    /**
     * @param  array{body?: ?string, client_message_id?: ?string, reply_to?: ?string, voice?: bool, duration?: ?int, announcement?: bool}  $data
     * @param  array<int, UploadedFile>  $uploads
     * @return array{0: Message, 1: bool} the message and whether it was created now
     */
    public function send(User $me, Conversation $conversation, ConversationMember $member, array $data, array $uploads = []): array
    {
        $clientId = $data['client_message_id'] ?? null;
        if ($clientId !== null) {
            $existing = Message::query()->where('sender_id', $me->id)->where('client_message_id', $clientId)->first();
            if ($existing !== null) {
                if ($existing->conversation_id !== $conversation->id) {
                    ApiAbort::with(__('chat.errors.duplicate_id'), 'duplicate_client_message_id', 409);
                }

                return [$existing->load(self::WITH), false];
            }
        }

        $this->ensureCanWrite($me, $conversation, $member, (bool) ($data['announcement'] ?? false));
        $body = $this->clean($data['body'] ?? null);
        if ($body === null && $uploads === []) {
            ApiAbort::with(__('chat.errors.empty'), 'message_empty', 422);
        }
        $replyId = null;
        if (! empty($data['reply_to'])) {
            $replyId = $conversation->messages()->where('uuid', $data['reply_to'])->value('id')
                ?? ApiAbort::with(__('chat.errors.reply_missing'), 'reply_not_found', 422);
        }
        $voice = (bool) ($data['voice'] ?? false);
        if ($conversation->type === ConversationType::Case) {
            $this->conversations->syncCase($conversation);
        }

        try {
            $message = DB::transaction(function () use ($me, $conversation, $body, $uploads, $clientId, $replyId, $voice, $data) {
                $message = $conversation->messages()->create([
                    'sender_id' => $me->id,
                    'client_message_id' => $clientId,
                    'type' => $voice ? MessageType::Voice : ($uploads !== [] ? MessageType::File : MessageType::Text),
                    'body' => $body,
                    'reply_to_id' => $replyId,
                    'is_announcement' => (bool) ($data['announcement'] ?? false),
                ]);
                foreach ($uploads as $upload) {
                    $stored = $this->files->store($upload, 'messages/'.$conversation->uuid);
                    $message->attachments()->create($stored + [
                        'conversation_id' => $conversation->id,
                        'duration_seconds' => $voice ? min((int) ($data['duration'] ?? 0), (int) config('legalworkspace.messaging.voice_max_seconds')) ?: null : null,
                    ]);
                }
                $this->afterNewMessage($conversation, $message, $me);

                return $message;
            });
        } catch (UniqueConstraintViolationException) {
            // The same retry arrived twice at once: return the one that was stored.
            return [Message::query()->where('sender_id', $me->id)->where('client_message_id', $clientId)->firstOrFail()->load(self::WITH), false];
        }

        $message->load(self::WITH);
        $this->broadcastNew($conversation, $message, $me);

        return [$message, true];
    }

    /** A system line ("… joined the group") written by the server. @param array<string, string> $params */
    public function system(Conversation $conversation, string $kind, array $params, ?User $actor = null): Message
    {
        $message = DB::transaction(function () use ($conversation, $kind, $params, $actor) {
            $message = $conversation->messages()->create([
                'sender_id' => null, 'type' => MessageType::System, 'system_kind' => $kind, 'properties' => $params,
            ]);
            $conversation->forceFill(['last_message_id' => $message->id, 'last_message_at' => $message->created_at])->save();
            if ($actor !== null) {
                $conversation->members()->where('user_id', $actor->id)->update(['last_read_message_id' => $message->id]);
            }

            return $message;
        });
        $this->realtime->conversation($conversation, 'message.sent', ['message' => $this->payloads->message($message->load(self::WITH))]);

        return $message;
    }

    public function edit(User $me, Message $message, Conversation $conversation, string $body): Message
    {
        if ($message->sender_id !== $me->id || $message->isDeleted() || $message->type === MessageType::System) {
            ApiAbort::with(__('chat.errors.cannot_edit'), 'message_not_editable', 403);
        }
        if ($message->created_at->lt(now()->subMinutes((int) config('legalworkspace.messaging.edit_minutes')))) {
            ApiAbort::with(__('chat.errors.edit_window'), 'message_edit_expired', 409);
        }
        $clean = $this->clean($body) ?? ApiAbort::with(__('chat.errors.empty'), 'message_empty', 422);
        $message->forceFill(['body' => $clean, 'edited_at' => now()])->save();
        $message->load(self::WITH);
        $this->realtime->conversation($conversation, 'message.updated', ['message' => $this->payloads->message($message)]);

        return $message;
    }

    /** Deleted for everyone: the sender, or a group admin; the files are removed from storage. */
    public function delete(User $me, Message $message, Conversation $conversation, ConversationMember $member): void
    {
        $adminInGroup = $conversation->isGroup() && $member->isAdmin();
        if ($message->isDeleted() || $message->type === MessageType::System || ($message->sender_id !== $me->id && ! $adminInGroup)) {
            ApiAbort::with(__('chat.errors.cannot_delete'), 'message_not_deletable', 403);
        }
        DB::transaction(function () use ($message, $me) {
            $message->attachments->each(fn (MessageAttachment $a) => $this->files->delete($a->disk, $a->path));
            $message->attachments()->delete();
            $message->reactions()->delete();
            $message->forceFill(['body' => null, 'deleted_at' => now(), 'deleted_by' => $me->id, 'pinned_at' => null])->save();
        });
        $this->realtime->conversation($conversation, 'message.deleted', ['message' => $message->uuid]);
    }

    public function react(User $me, Message $message, Conversation $conversation, ?string $emoji): Message
    {
        if ($message->isDeleted() || $message->type === MessageType::System) {
            ApiAbort::with(__('chat.errors.cannot_react'), 'message_not_reactable', 409);
        }
        if ($emoji === null) {
            MessageReaction::query()->where('message_id', $message->id)->where('user_id', $me->id)->delete();
        } else {
            MessageReaction::query()->updateOrCreate(['message_id' => $message->id, 'user_id' => $me->id], ['emoji' => $emoji]);
        }
        $message->load(self::WITH);
        $payload = $this->payloads->message($message);
        $this->realtime->conversation($conversation, 'reaction.changed', ['message' => $message->uuid, 'reactions' => $payload['reactions']]);

        return $message;
    }

    /**
     * Forwards a message into other conversations of the forwarder. A message of a case thread may
     * only go to that same case's thread, so case documents never reach a group or another person.
     *
     * @param  array<int, string>  $targets  conversation uuids
     * @return array<int, Message>
     */
    public function forward(User $me, Message $message, Conversation $source, array $targets): array
    {
        if ($message->isDeleted() || $message->type === MessageType::System) {
            ApiAbort::with(__('chat.errors.cannot_forward'), 'message_not_forwardable', 409);
        }
        $created = [];
        foreach (array_unique($targets) as $uuid) {
            [$target, $targetMember] = $this->access->find($me, $uuid);
            if ($source->type === ConversationType::Case && $target->id !== $source->id) {
                ApiAbort::with(__('chat.errors.forward_case'), 'forward_case_restricted', 422);
            }
            $this->ensureCanWrite($me, $target, $targetMember, false);
            $message->loadMissing('attachments');

            $new = DB::transaction(function () use ($me, $message, $target) {
                $copy = $target->messages()->create([
                    'sender_id' => $me->id, 'type' => $message->type, 'body' => $message->body, 'forwarded' => true,
                ]);
                foreach ($message->attachments as $attachment) {
                    $copy->attachments()->create([
                        'conversation_id' => $target->id,
                        'kind' => $attachment->kind,
                        'original_name' => $attachment->original_name,
                        'disk' => $this->files->diskName(),
                        'path' => $this->files->copy($attachment->disk, $attachment->path, 'messages/'.$target->uuid, $attachment->extension),
                        'extension' => $attachment->extension,
                        'mime_type' => $attachment->mime_type,
                        'size_bytes' => $attachment->size_bytes,
                        'duration_seconds' => $attachment->duration_seconds,
                    ]);
                }
                $this->afterNewMessage($target, $copy, $me);

                return $copy;
            });
            $new->load(self::WITH);
            $this->broadcastNew($target, $new, $me);
            $created[] = $new;
        }

        return $created;
    }

    /** Direct and case threads: any member; groups: admins. */
    public function pin(User $me, Message $message, Conversation $conversation, ConversationMember $member, bool $pinned): Message
    {
        if ($conversation->isGroup() && ! $member->isAdmin()) {
            ApiAbort::with(__('chat.errors.admins_only'), 'group_admin_required', 403);
        }
        if ($message->isDeleted() || $message->type === MessageType::System) {
            ApiAbort::with(__('chat.errors.cannot_pin'), 'message_not_pinnable', 409);
        }
        $message->forceFill(['pinned_at' => $pinned ? now() : null, 'pinned_by' => $pinned ? $me->id : null])->save();
        $message->load(self::WITH);
        $this->realtime->conversation($conversation, 'message.updated', ['message' => $this->payloads->message($message)]);

        return $message;
    }

    public function read(User $me, Conversation $conversation, ConversationMember $member, ?string $uuid): ConversationMember
    {
        $upTo = $uuid !== null ? $this->idOf($conversation, $uuid) : (int) $conversation->last_message_id;
        if ($upTo > (int) $member->last_read_message_id) {
            $unread = $conversation->messages()->where('id', '>', $upTo)->whereNotNull('sender_id')->where('sender_id', '!=', $me->id)
                ->whereNull('deleted_at')->count();
            $member->forceFill([
                'last_read_message_id' => $upTo,
                'last_delivered_message_id' => max($upTo, (int) $member->last_delivered_message_id),
                'last_read_at' => now(),
                'unread_count' => $unread,
            ])->save();
            if ($this->presence->readReceipts($me)) {
                $this->realtime->conversation($conversation, 'read', ['user' => $me->uuid, 'message' => $this->uuidOf($upTo)]);
            }
            $this->realtime->user($me, 'inbox.updated', ['conversation' => $conversation->uuid, 'unread_count' => $unread]);
        }

        return $member;
    }

    public function delivered(User $me, Conversation $conversation, ConversationMember $member, string $uuid): void
    {
        $upTo = $this->idOf($conversation, $uuid);
        if ($upTo > (int) $member->last_delivered_message_id) {
            $member->forceFill(['last_delivered_message_id' => $upTo])->save();
            $this->realtime->conversation($conversation, 'delivered', ['user' => $me->uuid, 'message' => $uuid]);
        }
    }

    /** @return Collection<int, Message> newest first, in conversations the user can open */
    public function search(User $me, string $term, int $limit = 50): Collection
    {
        $like = '%'.addcslashes(mb_strtolower(trim($term)), '%_\\').'%';

        return Message::query()
            ->whereIn('conversation_id', $this->access->memberships($me)->select('conversation_id'))
            ->whereNull('deleted_at')->whereNotNull('body')
            ->whereRaw('LOWER(body) LIKE ?', [$like])
            ->with(['conversation.legalCase', 'sender', 'attachments'])
            ->orderByDesc('id')->limit($limit)->get()
            // Case threads are re-checked (losing a case = losing its messages in search too).
            ->filter(fn (Message $m) => $m->conversation->type !== ConversationType::Case || $this->access->caseAllowed($me, $m->conversation->legalCase))
            ->values();
    }

    /** @return Builder<MessageAttachment> */
    public function media(Conversation $conversation, ?string $kind): Builder
    {
        return MessageAttachment::query()->where('conversation_id', $conversation->id)
            ->when($kind !== null, fn ($q) => $q->where('kind', $kind))
            ->with('message.sender')->orderByDesc('id');
    }

    public function ensureCanWrite(User $me, Conversation $conversation, ConversationMember $member, bool $announcement): void
    {
        if ($conversation->isClosed()) {
            ApiAbort::with(__('chat.errors.closed'), 'conversation_closed', 423);
        }
        if ($conversation->type === ConversationType::Direct) {
            $other = $conversation->activeMembers()->where('user_id', '!=', $me->id)->with('user')->first()?->user;
            if ($other === null || $this->contacts->blocked($me, $other)) {
                ApiAbort::with(__('chat.errors.blocked'), 'messaging_blocked', 403);
            }
            if (! $other->isActive()) {
                ApiAbort::with(__('chat.errors.not_allowed'), 'messaging_not_allowed', 403);
            }
        }
        if ($conversation->isGroup()) {
            $this->restrictions->ensureAllowed($me, RestrictionKind::Messaging);
            if (($conversation->posting === GroupPosting::Admins || $announcement) && ! $member->isAdmin()) {
                ApiAbort::with(__('chat.errors.admins_only'), 'group_admin_required', 403);
            }
        } elseif ($announcement) {
            ApiAbort::with(__('chat.errors.admins_only'), 'group_admin_required', 403);
        }
    }

    private function afterNewMessage(Conversation $conversation, Message $message, User $sender): void
    {
        $conversation->forceFill(['last_message_id' => $message->id, 'last_message_at' => $message->created_at])->save();
        $conversation->members()->whereNull('left_at')->where('user_id', '!=', $sender->id)->increment('unread_count');
        // Sending brings the conversation back from the archive for everyone, as in common chat apps.
        $conversation->members()->whereNull('left_at')->whereNotNull('archived_at')->where(fn ($q) => $q->whereNull('muted_until')->orWhere('muted_until', '<', now()))
            ->update(['archived_at' => null]);
        $conversation->members()->where('user_id', $sender->id)->update([
            'last_read_message_id' => $message->id, 'last_delivered_message_id' => $message->id, 'last_read_at' => now(), 'unread_count' => 0,
        ]);
    }

    private function broadcastNew(Conversation $conversation, Message $message, User $sender): void
    {
        $payload = $this->payloads->message($message);
        $payload['client_message_id'] = $message->client_message_id; // the sender's other devices match their pending copy
        $this->realtime->conversation($conversation, 'message.sent', ['message' => $payload]);
        $conversation->activeMembers()->with('user')->get()->each(fn (ConversationMember $m) => $m->user !== null
            ? $this->realtime->user($m->user, 'inbox.updated', ['conversation' => $conversation->uuid, 'unread_count' => $m->unread_count])
            : null);
        // Push notifications are sent by the queue worker, so a large group never slows the sender down.
        DB::afterCommit(fn () => SendChatPush::dispatch($message->id));
    }

    private function clean(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        // Control characters out (line breaks and tabs stay); stored as text, never as HTML.
        $text = trim((string) preg_replace('/[^\P{C}\n\t]+/u', '', $text));

        return $text === '' ? null : mb_substr($text, 0, (int) config('legalworkspace.messaging.max_length'));
    }

    private function idOf(Conversation $conversation, string $uuid): int
    {
        return (int) ($conversation->messages()->where('uuid', $uuid)->value('id')
            ?? ApiAbort::with(__('chat.errors.message_missing'), 'message_not_found', 404));
    }

    private function uuidOf(int $id): ?string
    {
        return Message::query()->whereKey($id)->value('uuid');
    }
}

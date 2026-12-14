<?php

namespace App\Services\Messaging;

use App\Enums\PresenceVisibility;
use App\Models\ConversationMember;
use App\Models\MessagingPresence;
use App\Models\User;

/**
 * Online / last-seen status with privacy (Phase 14). Activity is recorded when a person uses the chat
 * API (at most every 30 seconds) and by a light heartbeat while a chat screen is open; "online" means
 * active within `messaging.online_seconds`. A person sees someone's status only when that person's
 * setting allows it (everyone / contacts = people they share a conversation with / nobody) and, as in
 * common chat apps, only while sharing their own.
 */
class Presence
{
    public function settings(User $user): MessagingPresence
    {
        return MessagingPresence::query()->find($user->id)
            ?? new MessagingPresence(['user_id' => $user->id, 'last_seen_visibility' => PresenceVisibility::Contacts, 'read_receipts' => true]);
    }

    public function touch(User $user): void
    {
        $row = MessagingPresence::query()->find($user->id);
        if ($row === null) {
            MessagingPresence::query()->insertOrIgnore([
                'user_id' => $user->id, 'last_seen_at' => now(), 'last_seen_visibility' => PresenceVisibility::Contacts->value,
                'read_receipts' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return;
        }
        if ($row->last_seen_at === null || $row->last_seen_at->lt(now()->subSeconds(30))) {
            $row->forceFill(['last_seen_at' => now()])->save();
        }
    }

    /** @param  array{last_seen_visibility?: string, read_receipts?: bool}  $changes */
    public function update(User $user, array $changes): MessagingPresence
    {
        $row = $this->settings($user);
        $row->forceFill(array_filter([
            'last_seen_visibility' => isset($changes['last_seen_visibility']) ? PresenceVisibility::from($changes['last_seen_visibility']) : null,
            'read_receipts' => $changes['read_receipts'] ?? null,
        ], fn ($v) => $v !== null))->save();

        return $row;
    }

    public function readReceipts(User $user): bool
    {
        return (bool) ($this->settings($user)->read_receipts ?? true);
    }

    /** @return array{online: bool, last_seen_at: ?string}|null null = hidden */
    public function visibleTo(User $viewer, User $subject): ?array
    {
        if ($viewer->id === $subject->id) {
            return null;
        }
        $mine = $this->settings($viewer);
        $theirs = $this->settings($subject);
        if ($mine->last_seen_visibility === PresenceVisibility::Nobody || $theirs->last_seen_visibility === PresenceVisibility::Nobody) {
            return null;
        }
        if ($theirs->last_seen_visibility === PresenceVisibility::Contacts && ! $this->shareConversation($viewer, $subject)) {
            return null;
        }
        $seen = $theirs->last_seen_at;

        return [
            'online' => $seen !== null && $seen->gt(now()->subSeconds((int) config('legalworkspace.messaging.online_seconds'))),
            'last_seen_at' => $seen?->toIso8601String(),
        ];
    }

    private function shareConversation(User $a, User $b): bool
    {
        return ConversationMember::query()->where('user_id', $a->id)->whereNull('left_at')
            ->whereIn('conversation_id', ConversationMember::query()->select('conversation_id')->where('user_id', $b->id)->whereNull('left_at'))
            ->exists();
    }
}

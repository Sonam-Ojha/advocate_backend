<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * A real-time chat event (Phase 14) on a private channel: `conversation.{uuid}` for what happens in
 * a conversation (message.sent, message.updated, message.deleted, reaction.changed, read,
 * delivered, typing) and `user.{uuid}` for a person's inbox (inbox.updated, group.invitation).
 * Sent through Laravel Reverb; channel access is checked in routes/channels.php with the same
 * rules as the API. Sent at once (not queued) so a message arrives without waiting for a worker.
 */
class ChatEvent implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $channel,
        public readonly string $name,
        public readonly array $payload,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel($this->channel);
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}

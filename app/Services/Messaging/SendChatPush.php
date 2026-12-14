<?php

namespace App\Services\Messaging;

use App\Models\Message;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Push notifications for one new chat message (Phase 14), on the queue. Only ids travel through the
 * queue; the message text is never put in a notification.
 */
class SendChatPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $messageId) {}

    public function handle(ChatNotices $notices): void
    {
        $message = Message::query()->with(['conversation', 'sender'])->find($this->messageId);
        if ($message === null || $message->isDeleted() || $message->sender === null) {
            return;
        }
        $notices->newMessage($message, $message->conversation, $message->sender);
    }
}

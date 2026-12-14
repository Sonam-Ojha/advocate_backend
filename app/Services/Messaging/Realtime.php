<?php

namespace App\Services\Messaging;

use App\Events\ChatEvent;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends chat events through Reverb (Phase 14). A message is always stored first; if the real-time
 * server is down the event is skipped (logged without content) and clients catch up when they
 * reconnect (`after` cursor on the message list). Events go out after the database commit.
 */
class Realtime
{
    /** @param array<string, mixed> $payload */
    public function conversation(Conversation $conversation, string $name, array $payload, bool $toOthers = false): void
    {
        $this->send('conversation.'.$conversation->uuid, $name, $payload + ['conversation' => $conversation->uuid], $toOthers);
    }

    /** @param array<string, mixed> $payload */
    public function user(User|string $user, string $name, array $payload): void
    {
        $this->send('user.'.($user instanceof User ? $user->uuid : $user), $name, $payload, false);
    }

    /** @param array<string, mixed> $payload */
    private function send(string $channel, string $name, array $payload, bool $toOthers): void
    {
        DB::afterCommit(function () use ($channel, $name, $payload, $toOthers) {
            try {
                $event = new ChatEvent($channel, $name, $payload);
                $pending = broadcast($event);
                if ($toOthers) {
                    $pending->toOthers();
                }
                // The broadcast is sent when the pending object is released: do it inside the try.
                unset($pending);
            } catch (Throwable $e) {
                Log::warning('Chat event not broadcast.', ['event' => $name, 'error' => class_basename($e)]);
            }
        });
    }
}

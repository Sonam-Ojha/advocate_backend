<?php

namespace App\Services\Ai;

/**
 * Provider-neutral chat input: a system prompt and the conversation turns
 * ({role: user|assistant, content}), oldest first, ending with the user.
 */
final class AiChatRequest
{
    /**
     * @param  array<int, array{role: string, content: string}>  $messages
     */
    public function __construct(
        public readonly string $system,
        public readonly array $messages,
        public readonly int $maxOutputTokens,
    ) {}
}

<?php

namespace App\Services\Ai;

/**
 * Provider-neutral chat output with the token counts the provider reported.
 */
final class AiChatResult
{
    public function __construct(
        public readonly string $text,
        public readonly string $model,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly ?string $stopReason = null,
    ) {}
}

<?php

namespace App\Services\Ai;

use App\Enums\AiAction;
use App\Enums\AiProviderKey;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\User;

/**
 * One accepted assistant turn (Phase 10): every check has passed and the
 * user's message is stored; AiChat::run() calls the providers. Splitting the
 * two lets a streamed response report refusals as normal JSON errors before
 * the stream starts.
 */
final class AiTurn
{
    /** @param  list<AiProviderSettings>  $chain */
    public function __construct(
        public readonly User $user,
        public readonly AiConversation $conversation,
        public readonly array $chain,
        public readonly AiProviderKey $primary,
        public readonly AiChatRequest $request,
        public readonly AiGrounding $grounding,
        public readonly AiMessage $userMessage,
        public readonly ?AiAction $action,
        // Phase 16: the request slot held for this turn (AiUsage::reserve), released when run() ends.
        public readonly ?int $reservation = null,
    ) {}
}

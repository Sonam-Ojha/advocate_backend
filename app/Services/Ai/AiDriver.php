<?php

namespace App\Services\Ai;

/**
 * Common interface of every AI provider driver (Phase 09). A driver must
 * throw AiProviderException (never a provider SDK or HTTP exception) and
 * must not log prompts, answers or keys.
 */
interface AiDriver
{
    /** @throws AiProviderException */
    public function chat(AiChatRequest $request, AiProviderSettings $settings): AiChatResult;

    /** Checks credentials and the configured model without generating text. */
    public function test(AiProviderSettings $settings): AiConnectionResult;
}

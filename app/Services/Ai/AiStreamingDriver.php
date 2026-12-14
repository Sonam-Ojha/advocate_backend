<?php

namespace App\Services\Ai;

/**
 * A provider that can send its answer in pieces as it is generated (Phase 10).
 * `$onText` receives each new piece; the returned result holds the whole text.
 * A driver throws AiProviderException like chat(); the caller decides whether
 * a fallback is still possible (only while nothing was sent).
 */
interface AiStreamingDriver extends AiDriver
{
    /** @param  callable(string): void  $onText */
    public function stream(AiChatRequest $request, AiProviderSettings $settings, callable $onText): AiChatResult;
}

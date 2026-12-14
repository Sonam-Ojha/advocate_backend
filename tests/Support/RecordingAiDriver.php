<?php

namespace Tests\Support;

use App\Services\Ai\AiChatRequest;
use App\Services\Ai\AiChatResult;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiProviderSettings;
use App\Services\Ai\Drivers\MockDriver;

/**
 * The mock provider, recording every request it receives and answering with a
 * scripted text (Phase 10 tests: what the model was given, citation checks,
 * streaming failures). Never calls a real provider.
 */
class RecordingAiDriver extends MockDriver
{
    /** @var list<AiChatRequest> */
    public array $requests = [];

    public ?string $answer = null;

    /** Stream this many pieces, then fail (tests a failure after text was sent). */
    public ?int $failAfterPieces = null;

    public function chat(AiChatRequest $request, AiProviderSettings $settings): AiChatResult
    {
        $this->requests[] = $request;
        $result = parent::chat($request, $settings);

        return $this->answer !== null
            ? new AiChatResult($this->answer, $result->model, $result->inputTokens, max(1, (int) ceil(mb_strlen($this->answer) / 4)), 'end_turn')
            : $result;
    }

    public function stream(AiChatRequest $request, AiProviderSettings $settings, callable $onText): AiChatResult
    {
        if ($this->failAfterPieces === null) {
            return parent::stream($request, $settings, $onText);
        }
        $result = $this->chat($request, $settings);
        foreach (array_slice(preg_split('/(?<=\s)/u', $result->text) ?: [], 0, $this->failAfterPieces) as $piece) {
            $onText($piece);
        }
        throw new AiProviderException(AiProviderException::TIMEOUT);
    }

    /** The user's last turn as the model received it (question with its material). */
    public function lastPrompt(): string
    {
        $request = $this->requests[array_key_last($this->requests)];

        return (string) $request->messages[array_key_last($request->messages)]['content'];
    }
}

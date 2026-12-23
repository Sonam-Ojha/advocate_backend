<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiChatRequest;
use App\Services\Ai\AiChatResult;
use App\Services\Ai\AiConnectionResult;
use App\Services\Ai\AiPrompts;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiProviderSettings;
use App\Services\Ai\AiStreamingDriver;
use Illuminate\Support\Str;

/**
 * Offline provider for automated tests and local demos (no network, no
 * cost). It says plainly that it is a test answer. Refused outside the local
 * and testing environments (AiProviderKey::mockAllowed()).
 */
class MockDriver implements AiStreamingDriver
{
    public function chat(AiChatRequest $request, AiProviderSettings $settings): AiChatResult
    {
        if (! $settings->isConfigured()) {
            throw new AiProviderException(AiProviderException::NOT_CONFIGURED);
        }

        $last = $request->messages[array_key_last($request->messages)] ?? ['content' => ''];
        $question = Str::limit((string) $last['content'], 160);
        // Hindi when the conversation is in Hindi, or in `auto` for a question written in Devanagari.
        $hindi = str_contains($request->system, 'Always answer in Hindi')
            || (str_contains($request->system, AiPrompts::AUTO_INSTRUCTION) && preg_match('/\p{Devanagari}/u', (string) $last['content']) === 1);
        $text = $hindi
            ? "यह परीक्षण AI प्रदाता का नमूना उत्तर है (कोई वास्तविक AI नहीं)। आपका प्रश्न: \"{$question}\""
            : "This is a sample answer from the test AI provider (no real AI). Your question: \"{$question}\"";

        $input = $this->tokens($request->system) + array_sum(array_map(fn ($m) => $this->tokens($m['content']), $request->messages));

        return new AiChatResult($text, (string) ($settings->model ?: 'mock-1'), $input, $this->tokens($text), 'end_turn');
    }

    /** Sends the same answer word by word. */
    public function stream(AiChatRequest $request, AiProviderSettings $settings, callable $onText): AiChatResult
    {
        $result = $this->chat($request, $settings);
        foreach (preg_split('/(?<=\s)/u', $result->text) ?: [] as $piece) {
            if ($piece !== '') {
                $onText($piece);
            }
        }

        return $result;
    }

    public function test(AiProviderSettings $settings): AiConnectionResult
    {
        return $settings->isConfigured()
            ? new AiConnectionResult(true, null, (string) ($settings->model ?: 'mock-1'))
            : new AiConnectionResult(false, AiProviderException::NOT_CONFIGURED);
    }

    private function tokens(string $text): int
    {
        return (int) max(1, ceil(mb_strlen($text) / 4));
    }
}

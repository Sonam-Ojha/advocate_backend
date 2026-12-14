<?php

namespace App\Services\Ai\Legal;

use App\Models\AiRequest;
use App\Services\Ai\AiChatRequest;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiProviders;
use App\Services\Ai\AiProviderSettings;

/**
 * Turns a Hindi question into English search terms so it can be matched
 * against the (English) texts of the reference library: the local embedding
 * model compares English far better than Devanagari. Uses a model running on
 * this server only; without one the question is searched as written. The
 * translation is used for retrieval only, never shown and never stored.
 */
class LegalQueryTranslator
{
    public function __construct(private readonly AiProviders $providers) {}

    public static function isHindi(string $text): bool
    {
        return preg_match_all('/\p{Devanagari}/u', $text) >= 3 || self::isRomanHindi($text);
    }

    /** "dhara 302 mein kya saza hai": Hindi typed in Roman script. */
    public static function isRomanHindi(string $text): bool
    {
        return preg_match_all('/\b(?:kya|hai|hain|kaise|kab|kyon|kyun|kaun|kitni|kitna|mein|nahi|nahin|hota|hoti|sakta|sakti|sakte|batao|bataiye|ke\s+liye|ki|ka|dhara|adalat|saza|zamanat|jamanat|mukadma|kanoon)\b/iu', $text) >= 2;
    }

    /** @param  array{user_id?: ?int, conversation_id?: ?int}  $audit */
    public function toEnglish(string $question, array $audit = []): ?string
    {
        if (! config('legalworkspace.ai.library.translate_queries') || ! self::isHindi($question)) {
            return null;
        }
        $settings = $this->localProvider();
        if ($settings === null) {
            return null;
        }

        $started = hrtime(true);
        $result = null;
        $error = null;
        try {
            $result = $this->providers->driver($settings->key)->chat(new AiChatRequest(
                'You translate questions about Indian law from Hindi (in Devanagari or in Roman script) into English for a search engine. '
                .'Reply with the English translation only, on one line, keeping section numbers, act names and case names. No explanation.',
                [['role' => 'user', 'content' => mb_substr($question, 0, 1000)]],
                160,
            ), $settings);
        } catch (AiProviderException $e) {
            $error = $e->errorCode;
        }

        AiRequest::query()->create([
            'user_id' => $audit['user_id'] ?? null,
            'conversation_id' => $audit['conversation_id'] ?? null,
            'purpose' => AiRequest::PURPOSE_SEARCH_QUERY,
            'provider' => $settings->key->value,
            'model' => $result?->model ?? $settings->model,
            'attempt' => 1,
            'status' => $result !== null ? 'succeeded' : 'failed',
            'error_code' => $error,
            'input_tokens' => $result?->inputTokens ?? 0,
            'output_tokens' => $result?->outputTokens ?? 0,
            'total_tokens' => ($result?->inputTokens ?? 0) + ($result?->outputTokens ?? 0),
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'cost' => 0,
            'cost_source' => 'local',
            'currency' => 'USD',
            'created_at' => now(),
        ]);

        $text = $result !== null ? trim((string) preg_replace('/\s+/u', ' ', $result->text)) : '';

        // Only an answer that really is English is of any use to the search.
        return preg_match_all('/\b[A-Za-z]{3,}\b/', $text) >= 2 ? mb_substr($text, 0, 500) : null;
    }

    private function localProvider(): ?AiProviderSettings
    {
        foreach ($this->providers->chain() as $settings) {
            if (! $settings->isExternal()) {
                return $settings;
            }
        }

        return null;
    }
}

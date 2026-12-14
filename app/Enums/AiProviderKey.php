<?php

namespace App\Enums;

/**
 * AI providers (Phase 09). Drivers live in App\Services\Ai\Drivers;
 * `mock` is the offline provider for automated tests and local demos and
 * is refused outside the local and testing environments.
 */
enum AiProviderKey: string
{
    case Claude = 'claude';
    case OpenAi = 'openai';
    case Ollama = 'ollama';
    case Mock = 'mock';

    public function label(): string
    {
        return match ($this) {
            self::Claude => 'Claude (Anthropic)',
            self::OpenAi => 'OpenAI',
            self::Ollama => 'Ollama (local)',
            self::Mock => 'Mock (testing)',
        };
    }

    /** Whether the provider needs an API key. */
    public function needsApiKey(): bool
    {
        return $this === self::Claude || $this === self::OpenAi;
    }

    /** Whether the provider accepts a base URL override. */
    public function hasBaseUrl(): bool
    {
        return $this !== self::Mock;
    }

    /**
     * Providers offered in this environment (the mock provider only where it
     * is allowed).
     *
     * @return array<int, self>
     */
    public static function available(): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $key) => $key !== self::Mock || self::mockAllowed(),
        ));
    }

    public static function mockAllowed(): bool
    {
        return (bool) config('legalworkspace.ai.mock_enabled')
            && app()->environment(['local', 'testing']);
    }
}

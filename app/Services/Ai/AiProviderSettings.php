<?php

namespace App\Services\Ai;

use App\Enums\AiProviderKey;

/**
 * Resolved settings of one provider for a call: database values from the
 * Super Admin, falling back to .env (config('legalworkspace.ai.providers')).
 */
final class AiProviderSettings
{
    public function __construct(
        public readonly AiProviderKey $key,
        public readonly bool $enabled,
        public readonly ?string $model,
        public readonly ?string $baseUrl,
        #[\SensitiveParameter]
        public readonly ?string $apiKey,
        public readonly string $apiKeySource, // database | environment | none
        public readonly int $timeoutSeconds,
        public readonly int $connectTimeoutSeconds,
        public readonly ?string $inputPricePerMillion,
        public readonly ?string $outputPricePerMillion,
    ) {}

    /** Has everything a call needs (key where required, a model). */
    public function isConfigured(): bool
    {
        if ($this->key === AiProviderKey::Mock) {
            return AiProviderKey::mockAllowed();
        }
        if ($this->key->needsApiKey() && ($this->apiKey === null || $this->apiKey === '')) {
            return false;
        }

        return $this->model !== null && $this->model !== '' && $this->baseUrl !== null && $this->baseUrl !== '';
    }

    public function isUsable(): bool
    {
        return $this->enabled && $this->isConfigured();
    }

    /**
     * Whether messages leave this server for a third party. Claude and OpenAI
     * always do; Ollama does only when its base URL is not on this machine or
     * a private network.
     */
    public function isExternal(): bool
    {
        return match ($this->key) {
            AiProviderKey::Claude, AiProviderKey::OpenAi => true,
            AiProviderKey::Mock => false,
            AiProviderKey::Ollama => ! self::isLocalUrl($this->baseUrl),
        };
    }

    public static function isLocalUrl(?string $url): bool
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        $host = trim($host, '[]');
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || $host === 'host.docker.internal') {
            return $host !== '';
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }

        return false;
    }

    public function url(string $path): string
    {
        return rtrim((string) $this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}

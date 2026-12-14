<?php

namespace App\Services\Courts;

use App\Enums\CourtProviderKey;

/** The effective settings of one court data provider (database row ?? .env). The key never leaves the backend. */
final class CourtProviderSettings
{
    public function __construct(
        public readonly CourtProviderKey $key,
        public readonly bool $enabled,
        public readonly ?string $baseUrl,
        public readonly ?string $apiKey,
        public readonly string $apiKeySource,
        public readonly int $timeoutSeconds,
    ) {}

    public function isConfigured(): bool
    {
        return (! $this->key->hasBaseUrl() || ($this->baseUrl !== null && $this->baseUrl !== ''))
            && (! $this->key->needsApiKey() || $this->apiKey !== null);
    }

    public function isUsable(): bool
    {
        return $this->enabled && $this->isConfigured();
    }
}

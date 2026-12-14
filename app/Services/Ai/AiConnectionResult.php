<?php

namespace App\Services\Ai;

/**
 * Result of a connection test: reachable with valid credentials, and whether
 * the configured model exists. Tests use free endpoints (model lookup), so
 * they spend no tokens.
 */
final class AiConnectionResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $errorCode = null,
        public readonly ?string $model = null,
    ) {}
}

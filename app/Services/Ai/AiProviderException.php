<?php

namespace App\Services\Ai;

use RuntimeException;
use Throwable;

/**
 * A provider call that did not produce an answer. `errorCode` is a stable,
 * provider-neutral code (stored on ai_requests / ai_messages and translated by
 * the clients); the provider's own message is never shown to users.
 */
class AiProviderException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const AUTHENTICATION_FAILED = 'authentication_failed';

    public const MODEL_NOT_FOUND = 'model_not_found';

    public const RATE_LIMITED = 'rate_limited';

    public const TIMEOUT = 'timeout';

    public const CONNECTION_FAILED = 'connection_failed';

    public const PROVIDER_UNAVAILABLE = 'provider_unavailable';

    public const BAD_REQUEST = 'bad_request';

    public const REFUSED = 'refused';

    public const EMPTY_RESPONSE = 'empty_response';

    public const PROVIDER_ERROR = 'provider_error';

    public function __construct(
        public readonly string $errorCode,
        string $message = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, 0, $previous);
    }

    /** Whether another provider may be tried (a refusal is final). */
    public function allowsFallback(): bool
    {
        return $this->errorCode !== self::REFUSED;
    }

    /** Maps an HTTP status from a provider to a code. */
    public static function fromStatus(int $status, ?Throwable $previous = null): self
    {
        $code = match (true) {
            $status === 401, $status === 403 => self::AUTHENTICATION_FAILED,
            $status === 404 => self::MODEL_NOT_FOUND,
            $status === 408 => self::TIMEOUT,
            $status === 429 => self::RATE_LIMITED,
            $status >= 500 => self::PROVIDER_UNAVAILABLE,
            $status >= 400 => self::BAD_REQUEST,
            default => self::PROVIDER_ERROR,
        };

        return new self($code, 'HTTP '.$status, $previous);
    }

    /** Timeout or connection failure from a transport message. */
    public static function fromTransport(Throwable $e): self
    {
        $message = strtolower($e->getMessage());
        $timedOut = str_contains($message, 'timed out') || str_contains($message, 'timeout') || str_contains($message, 'curl error 28');

        return new self($timedOut ? self::TIMEOUT : self::CONNECTION_FAILED, $timedOut ? 'timeout' : 'connection failed', $e);
    }
}

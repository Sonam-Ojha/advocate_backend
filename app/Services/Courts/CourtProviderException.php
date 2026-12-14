<?php

namespace App\Services\Courts;

use RuntimeException;

/** A court data provider failed. `errorCode` is stable and safe to store and show; the message never is. */
class CourtProviderException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const CASE_NOT_FOUND = 'case_not_found';

    public const UNAUTHORIZED = 'unauthorized';

    public const RATE_LIMITED = 'rate_limited';

    public const TIMEOUT = 'timeout';

    public const UNREACHABLE = 'unreachable';

    public const PROVIDER_ERROR = 'provider_error';

    public const BAD_RESPONSE = 'bad_response';

    public const NOT_ALLOWED = 'not_allowed';

    public function __construct(public readonly string $errorCode)
    {
        parent::__construct("Court data provider error: {$errorCode}");
    }
}

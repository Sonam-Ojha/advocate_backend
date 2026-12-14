<?php

namespace App\Support\Api;

use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Stops the request with a standard error envelope.
 */
final class ApiAbort
{
    /** @param  array<string, mixed>  $meta  extra details for the client (Phase 14: restriction end dates) */
    public static function with(string $message, string $code, int $status, array $meta = []): never
    {
        throw new HttpResponseException(ApiResponse::error($message, $code, $status, meta: $meta ?: null));
    }
}

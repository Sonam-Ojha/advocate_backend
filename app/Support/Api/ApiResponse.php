<?php

namespace App\Support\Api;

use Illuminate\Http\JsonResponse;

/**
 * Builds the JSON envelope used by every API endpoint.
 *
 * Success: { "success": true,  "data": ..., "message": ?, "meta": ? }
 * Failure: { "success": false, "message": "...", "code": "...", "errors": ? }
 *
 * Keep in sync with frontend/src/lib/api/types.ts and app/src/lib/api/types.ts.
 */
final class ApiResponse
{
    /** Keep Hindi and other scripts readable in responses and logs. */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @param  array<string, mixed>  $meta
     */
    public static function success(mixed $data = null, ?string $message = null, int $status = 200, array $meta = []): JsonResponse
    {
        $payload = ['success' => true, 'data' => $data];

        if ($message !== null) {
            $payload['message'] = $message;
        }

        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return new JsonResponse($payload, $status, [], self::JSON_FLAGS);
    }

    /**
     * @param  array<string, array<int, string>>|null  $errors
     * @param  array<string, string>  $headers
     */
    public static function error(string $message, string $code, int $status, ?array $errors = null, array $headers = [], ?array $meta = null): JsonResponse
    {
        $payload = ['success' => false, 'message' => $message, 'code' => $code];

        if ($errors !== null) {
            $payload['errors'] = $errors;
        }
        if ($meta !== null) {
            $payload['meta'] = $meta;
        }

        return new JsonResponse($payload, $status, $headers, self::JSON_FLAGS);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\System;

use App\Http\Controllers\Controller;
use App\Support\Api\ApiResponse;
use App\Support\PlatformConfig;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/config
 *
 * Public, non-secret platform configuration consumed by the web frontend and
 * the mobile app at start-up: branding, languages, enabled auth methods and
 * feature flags.
 */
class ConfigController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return ApiResponse::success(PlatformConfig::publicPayload());
    }
}

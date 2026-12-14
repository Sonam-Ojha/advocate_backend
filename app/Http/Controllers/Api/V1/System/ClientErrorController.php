<?php

namespace App\Http\Controllers\Api\V1\System;

use App\Enums\ErrorSource;
use App\Http\Controllers\Controller;
use App\Services\System\ErrorMonitor;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/client-errors (Phase 19, D9): crash reports from the website and the mobile app. Public (a crash can happen before
 * sign-in), throttled (`client-errors`), open during maintenance. A small payload only; the text is cleaned before it is stored and
 * the answer never says how the report was grouped.
 */
class ClientErrorController extends Controller
{
    public function __invoke(Request $request, ErrorMonitor $monitor): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', Rule::in([ErrorSource::Web->value, ErrorSource::App->value])],
            'message' => ['required', 'string', 'max:2000'],
            'name' => ['nullable', 'string', 'max:120'],
            'stack' => ['nullable', 'string', 'max:8000'],
            'route' => ['nullable', 'string', 'max:300'],
            'platform' => ['nullable', Rule::in(['web', 'android', 'ios'])],
            'app_version' => ['nullable', 'string', 'regex:/^\d{1,4}(\.\d{1,4}){0,3}$/'],
        ]);
        if ($data['source'] === ErrorSource::Web->value) {
            $data['platform'] = 'web';
        }

        $monitor->captureClient($data, $request);

        return ApiResponse::success(['received' => true], status: 202);
    }
}

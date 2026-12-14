<?php

namespace App\Http\Controllers\Api\V1\Ai;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiUsage;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An advocate's own AI usage (Phase 16, docs/AI_MANAGEMENT.md): today's and this month's requests and tokens against the
 * limits in force (complimentary profile, plan caps and adjustments included), what is left and when each window resets.
 * The same summary is `usage` in GET /ai/status.
 */
class AiUsageStatusController extends Controller
{
    public function __construct(private readonly AiUsage $usage) {}

    /** GET /api/v1/ai/usage */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            ...$this->usage->summary($user),
            'in_progress' => $this->usage->pending($user),
            'timezone' => (string) config('legalworkspace.ai.timezone', 'UTC'),
        ]);
    }
}

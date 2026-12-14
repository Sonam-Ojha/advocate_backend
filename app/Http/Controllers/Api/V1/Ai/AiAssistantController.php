<?php

namespace App\Http\Controllers\Api\V1\Ai;

use App\Http\Controllers\Controller;
use App\Services\Ai\AiChat;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * AI assistant availability, usage and external-provider consent (Phase 09).
 */
class AiAssistantController extends Controller
{
    public function __construct(private readonly AiChat $chat) {}

    /** GET /api/v1/ai/status */
    public function status(Request $request): JsonResponse
    {
        return ApiResponse::success($this->chat->status($request->user()));
    }

    /** POST /api/v1/ai/consent — "I understand my messages go to an external AI provider." */
    public function consent(Request $request): JsonResponse
    {
        $request->validate(['accepted' => ['required', 'accepted']]);
        $this->chat->consent($request->user());

        return ApiResponse::success($this->chat->status($request->user()), __('ai.consent_saved'));
    }

    /** DELETE /api/v1/ai/consent */
    public function withdraw(Request $request): JsonResponse
    {
        $this->chat->withdrawConsent($request->user());

        return ApiResponse::success($this->chat->status($request->user()), __('ai.consent_withdrawn'));
    }
}

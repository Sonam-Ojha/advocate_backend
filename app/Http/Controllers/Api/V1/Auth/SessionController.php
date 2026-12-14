<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Auth\AuthSession;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    public function __construct(private readonly AuthSession $session) {}

    /** GET /api/v1/auth/me */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('advocateProfile');

        return ApiResponse::success(UserResource::make($user)->resolve($request));
    }

    /** POST /api/v1/auth/logout — this browser session or this device's token. */
    public function logout(Request $request): JsonResponse
    {
        $this->session->end($request);

        return ApiResponse::success(null, __('auth_api.signed_out'));
    }

    /**
     * POST /api/v1/auth/logout-all — revokes every mobile token and ends every
     * website session of the account (Phase 19, D3: the other browsers are refused
     * on their next request with 401 `session_ended`), then this session or token.
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->tokens()->delete();
        app(UserSessions::class)->endAll($user, UserSessions::LOGOUT_ALL);
        $this->session->end($request, UserSessions::LOGOUT_ALL);

        return ApiResponse::success(null, __('auth_api.signed_out_everywhere'));
    }
}

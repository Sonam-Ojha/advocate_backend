<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Services\Auth\AuthSession;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account's own website sessions (Phase 19, D3). The list is part of GET account/devices (`kind: web`).
 */
class AccountSessionController extends Controller
{
    public function __construct(
        private readonly UserSessions $sessions,
        private readonly AuthSession $auth,
    ) {}

    /** DELETE /api/v1/account/sessions/{uuid} — ends one website session (this one too: that is signing out here). */
    public function destroy(Request $request, string $session): JsonResponse
    {
        $user = $request->user();
        $row = $this->sessions->findOpen($user, $session);
        if ($row === null) {
            return ApiResponse::error(__('security.errors.session_not_found'), 'not_found', 404);
        }
        $current = $this->sessions->current($request);
        if ($current !== null && $current->id === $row->id) {
            $this->auth->end($request, UserSessions::SIGNED_OUT);
        } else {
            $this->sessions->endOther($row, UserSessions::SIGNED_OUT_ELSEWHERE);
        }

        return ApiResponse::success(null, __('security.messages.session_ended'));
    }
}

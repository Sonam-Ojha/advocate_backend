<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Services\Account\EmailVerification;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Email ownership verification with a one-time code (Phase 09).
 */
class EmailVerificationController extends Controller
{
    public function __construct(private readonly EmailVerification $verification) {}

    /** POST /api/v1/account/email/verification — sends a code to the profile email. */
    public function send(Request $request): JsonResponse
    {
        $result = $this->verification->send($request->user());

        return ApiResponse::success(
            $result,
            $result['delivery'] === 'sent' ? __('auth_api.email_code_sent') : __('auth_api.email_code_pending'),
        );
    }

    /** POST /api/v1/account/email/verify {code} */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{4,8}$/']]);
        $user = $this->verification->verify($request->user(), $data['code']);

        return ApiResponse::success(['user' => new UserResource($user)], __('auth_api.email_verified'));
    }
}

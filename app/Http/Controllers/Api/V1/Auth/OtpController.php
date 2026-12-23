<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\AuthMethod;
use App\Enums\OtpPurpose;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\OtpLoginRequest;
use App\Http\Requests\Auth\OtpSendRequest;
use App\Models\User;
use App\Services\Auth\AuthEvents;
use App\Services\Auth\AuthSession;
use App\Services\Otp\OtpService;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class OtpController extends Controller
{
    public function __construct(private readonly OtpService $otp) {}

    /**
     * POST /api/v1/auth/otp/send
     *
     * For "login" the response is identical whether or not the number is
     * registered (no account enumeration); unknown numbers receive nothing.
     * For "register" an already registered number is a validation error.
     */
    public function send(OtpSendRequest $request): JsonResponse
    {
        $phone = $request->validated('phone');
        $purpose = OtpPurpose::from($request->validated('purpose'));
        $user = User::query()->where('phone', $phone)->first();

        if ($purpose === OtpPurpose::Register && $user) {
            throw ValidationException::withMessages(['phone' => [__('validation.unique', ['attribute' => __('auth_api.attributes.phone')])]]);
        }

        $deliver = $purpose === OtpPurpose::Register
            || ($user !== null && $user->isActive() && ! $user->hasRole(PlatformRole::SuperAdmin->value));

        $result = $this->otp->issue($phone, $purpose, $user?->preferred_locale ?? app()->getLocale(), $request->ip(), $deliver);

        $data = [
            'phone' => $phone,
            'expires_in' => $result['expires_in'],
            'resend_in' => $result['resend_in'],
        ];

        if ($this->otp->exposesTestCode($phone)) {
            // Development test adapter, or one of the team's demo numbers.
            $data['test_code'] = $result['test_code'];
        }

        return ApiResponse::success($data, __('auth_api.otp_sent'));
    }

    /** POST /api/v1/auth/otp/login */
    public function login(OtpLoginRequest $request, AuthSession $session, AuthEvents $events): JsonResponse
    {
        $phone = $request->validated('phone');
        $user = User::query()->where('phone', $phone)->first();

        if (! $this->otp->verify($phone, OtpPurpose::Login, $request->validated('code')) || ! $user) {
            $events->loginFailed(AuthMethod::Otp, AuthEvents::INVALID_CODE, $user, $phone);
            throw ValidationException::withMessages(['code' => [__('auth_api.otp_invalid')]]);
        }

        if ($user->hasRole(PlatformRole::SuperAdmin->value)) {
            $events->loginFailed(AuthMethod::Otp, AuthEvents::ADMIN_SIGN_IN_REQUIRED, $user);
            ApiAbort::with(__('auth_api.admin_sign_in_required'), 'admin_sign_in_required', 403);
        }

        if ($user->phone_verified_at === null) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }

        return ApiResponse::success($session->start($request, $user, AuthMethod::Otp), __('auth_api.signed_in'));
    }
}

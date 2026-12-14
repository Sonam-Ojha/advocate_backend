<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\User;
use App\Notifications\Account\PasswordChangedNotification;
use App\Services\Auth\PasswordResetCodes;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class PasswordResetController extends Controller
{
    public function __construct(private readonly PasswordResetCodes $codes) {}

    /**
     * POST /api/v1/auth/password/forgot
     *
     * Always answers the same way (no account enumeration). Clients, and anyone asking from the app, get a code to enter in the app
     * (`PasswordResetCodes`, #198); advocates and Super Admins on the website get a link to its reset page
     * (FRONTEND_APP_URL/reset-password).
     */
    public function forgot(Request $request): JsonResponse
    {
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:191']]);

        $user = User::query()->where('email', $data['email'])->first();
        if ($user !== null && $this->codes->wantsCode($user, $request)) {
            $extra = $this->codes->send($user);

            return ApiResponse::success($extra === [] ? null : $extra, __('auth_api.reset_link_sent'));
        }

        // #199 (Phase 19, D12): every answer is the generic one. A request inside the broker's throttle sends nothing, and a
        // mail failure is reported to the error log, not returned — neither reveals whether the account exists.
        try {
            Password::sendResetLink($data);
        } catch (Throwable $e) {
            report($e);
        }

        return ApiResponse::success(null, __('auth_api.reset_link_sent'));
    }

    /**
     * POST /api/v1/auth/password/reset — sets a new password and signs the
     * user out everywhere (all mobile tokens revoked; every website session ended,
     * Phase 19 D3). With `code` (the app) the
     * code from the email is checked; with `token` (the website's link) the
     * broker's token, which clients never get (#198: refused for them).
     */
    public function reset(ResetPasswordRequest $request): JsonResponse
    {
        if ($request->filled('code')) {
            $this->codes->reset($request->validated('email'), (string) $request->validated('code'), $request->validated('password'));

            return ApiResponse::success(null, __('auth_api.password_reset'));
        }

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user, string $password) {
                if ($user->hasRole(PlatformRole::Client->value)) {
                    ApiAbort::with(__('auth_api.client_app_only'), 'client_app_only', 403);
                }
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();
                app(UserSessions::class)->endAll($user, UserSessions::PASSWORD_RESET);
                $user->notify(new PasswordChangedNotification(viaReset: true));

                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }

        return ApiResponse::success(null, __('auth_api.password_reset'));
    }
}

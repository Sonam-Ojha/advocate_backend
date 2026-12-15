<?php

namespace App\Http\Controllers\Api\V1\Account;

use App\Enums\OrganizationType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UpdateAdvocateProfileRequest;
use App\Http\Requests\Account\UpdatePasswordRequest;
use App\Http\Requests\Account\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\Organization;
use App\Notifications\Account\PasswordChangedNotification;
use App\Services\Auth\UserSessions;
use App\Support\Api\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class ProfileController extends Controller
{
    /** PATCH /api/v1/account/profile — name, email, preferred language. */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validated();

        if (array_key_exists('name', $data)) {
            // An individual practice named after its owner (e.g. the placeholder from a mobile-only sign-up) follows the new name.
            if ($data['name'] !== $user->name) {
                Organization::query()
                    ->where('owner_id', $user->id)
                    ->where('type', OrganizationType::IndividualPractice)
                    ->where('name', $user->name)
                    ->update(['name' => $data['name']]);
            }
            $user->name = $data['name'];
        }
        if (array_key_exists('email', $data) && $data['email'] !== $user->email) {
            $user->email = $data['email'];
            $user->email_verified_at = null;
        }
        if (array_key_exists('locale', $data)) {
            $user->preferred_locale = $data['locale'];
        }
        $user->save();

        return ApiResponse::success(UserResource::make($user->load('advocateProfile'))->resolve($request), __('auth_api.profile_updated'));
    }

    /**
     * PUT /api/v1/account/password — change (or, for OTP-only accounts, set)
     * the password. Other devices are signed out; this one stays signed in.
     */
    public function password(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasPassword() && ! Hash::check((string) $request->validated('current_password'), $user->password)) {
            throw ValidationException::withMessages(['current_password' => [__('auth.password')]]);
        }

        if ($user->email === null) {
            // A password is only useful with an email to sign in with.
            throw ValidationException::withMessages(['password' => [__('auth_api.password_requires_email')]]);
        }

        $user->forceFill(['password' => $request->validated('password')])->save();

        $current = $user->currentAccessToken();
        $user->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))
            ->delete();
        // Phase 19 (D3): the other website sessions end as well (this one stays when the change is made on the website).
        app(UserSessions::class)->endAll($user, UserSessions::PASSWORD_CHANGED, $current instanceof PersonalAccessToken ? null : $request);

        $user->notify(new PasswordChangedNotification);

        return ApiResponse::success(UserResource::make($user->load('advocateProfile'))->resolve($request), __('auth_api.password_updated'));
    }

    /** PATCH /api/v1/account/advocate-profile — advocates only (permission middleware). */
    public function advocate(UpdateAdvocateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->advocateProfile()->updateOrCreate([], $request->validated());

        return ApiResponse::success(UserResource::make($user->load('advocateProfile'))->resolve($request), __('auth_api.profile_updated'));
    }

    /**
     * GET /api/v1/account/devices — mobile app sign-ins (Sanctum tokens, `kind: app`, ended with DELETE devices/{id}) and,
     * since Phase 19 (D3), website sessions (`kind: web`, `id` = uuid, ended with DELETE account/sessions/{uuid}).
     */
    public function devices(Request $request, UserSessions $sessions): JsonResponse
    {
        $user = $request->user();
        $current = $user->currentAccessToken();
        $currentId = $current instanceof PersonalAccessToken ? $current->getKey() : null;
        $currentSession = $currentId === null ? $sessions->current($request) : null;

        $web = $sessions->open($user)->map(fn ($row) => $sessions->payload($row, $currentSession));

        $devices = $user->tokens()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('last_used_at')
            ->latest('id')
            ->get()
            ->map(fn (PersonalAccessToken $token) => [
                'id' => (string) $token->getKey(),
                'kind' => 'app',
                'name' => $token->name,
                'network' => null,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'current' => $token->getKey() === $currentId,
            ])
            ->values();

        return ApiResponse::success($devices->concat($web)->values());
    }

    /** DELETE /api/v1/account/devices/{id} — sign one device out. */
    public function revokeDevice(Request $request, string $id): JsonResponse
    {
        $deleted = $request->user()->tokens()->whereKey($id)->delete();

        abort_if($deleted === 0, 404);

        return ApiResponse::success(null, __('auth_api.device_signed_out'));
    }
}

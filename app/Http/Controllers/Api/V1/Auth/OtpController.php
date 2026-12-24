<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\RegisterUser;
use App\Enums\AuthMethod;
use App\Enums\OtpPurpose;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\OtpLoginRequest;
use App\Http\Requests\Auth\OtpSendRequest;
use App\Models\ClientInvitation;
use App\Models\User;
use App\Services\Auth\AuthEvents;
use App\Services\Auth\AuthSession;
use App\Services\Otp\OtpService;
use App\Services\Practice\ClientInvitations;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sign-in with the mobile number and a one-time code.
 *
 * Owner decision 2026-12-23 ("ikdam easy"): a client invited by their advocate signs in like anyone else, with the invited
 * number and the OTP; there is no link to paste. The first sign-in makes the client account (the name from the advocate's
 * client record) and links every open invitation of that number; a later invitation is linked at the next sign-in. Clients
 * still never sign up without an invitation (owner rule 2026-12-15), and only in the mobile app (#198).
 */
class OtpController extends Controller
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly ClientInvitations $invitations,
    ) {}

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
            || ($user !== null && $user->isActive() && ! $user->hasRole(PlatformRole::SuperAdmin->value))
            // A number an advocate invited: its first sign-in makes the client account (in the app only).
            || ($purpose === OtpPurpose::Login && $user === null && ! AuthSession::isWebRequest($request)
                && $this->invitations->openForPhone($phone)->isNotEmpty());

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
        $invited = $user === null ? $this->invitations->openForPhone($phone) : new Collection;

        if (! $this->otp->verify($phone, OtpPurpose::Login, $request->validated('code')) || ($user === null && $invited->isEmpty())) {
            $events->loginFailed(AuthMethod::Otp, AuthEvents::INVALID_CODE, $user, $phone);
            throw ValidationException::withMessages(['code' => [__('auth_api.otp_invalid')]]);
        }

        if ($user === null) {
            return $this->firstClientSignIn($request, $phone, $invited, $session);
        }

        if ($user->hasRole(PlatformRole::SuperAdmin->value)) {
            $events->loginFailed(AuthMethod::Otp, AuthEvents::ADMIN_SIGN_IN_REQUIRED, $user);
            ApiAbort::with(__('auth_api.admin_sign_in_required'), 'admin_sign_in_required', 403);
        }

        if ($user->phone_verified_at === null) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }
        if ($user->hasRole(PlatformRole::Client->value)) {
            $this->linkNewInvitations($user, $phone);
        }

        return ApiResponse::success($session->start($request, $user, AuthMethod::Otp), __('auth_api.signed_in'));
    }

    /**
     * The first sign-in of an invited number: the client account is made and linked to the invitations in one transaction.
     *
     * @param  Collection<int, ClientInvitation>  $invited
     */
    private function firstClientSignIn(Request $request, string $phone, Collection $invited, AuthSession $session): JsonResponse
    {
        if (AuthSession::isWebRequest($request)) {
            ApiAbort::with(__('auth_api.client_app_only'), 'client_app_only', 403);
        }

        $newest = $invited->first();
        $locale = $newest->client->preferred_locale;
        $linked = [];
        $user = app(RegisterUser::class)->handle(PlatformRole::Client, [
            'name' => $newest->client->name,
            'phone' => $phone,
            'phone_verified' => true,
            'locale' => array_key_exists((string) $locale, (array) config('legalworkspace.localization.supported_locales')) ? $locale : app()->getLocale(),
        ], function (User $user) use ($invited, &$linked): void {
            $linked = $this->invitations->claimAll($user, $invited);
        });
        foreach ($linked as [$invitation, $client]) {
            $this->invitations->afterAccept($invitation, $client);
        }

        $payload = $session->start($request, $user, AuthMethod::Otp, announceNewDevice: false, registration: true);
        $client = $linked[0][1];
        $payload['invitation'] = [
            'accepted' => true,
            'client_name' => $client->name,
            'cases_count' => $client->cases()->whereNull('cases.archived_at')->count(),
        ];

        return ApiResponse::success($payload, __('auth_api.registered'));
    }

    /** A client who signs in with their number also takes invitations sent to it since (best effort: never blocks the sign-in). */
    private function linkNewInvitations(User $user, string $phone): void
    {
        $open = $this->invitations->openForPhone($phone);
        if ($open->isEmpty()) {
            return;
        }
        try {
            $linked = DB::transaction(fn () => $this->invitations->claimAll($user, $open));
        } catch (HttpResponseException) {
            return; // Taken or closed in the meantime: the invitation screen still offers it.
        }
        foreach ($linked as [$invitation, $client]) {
            $this->invitations->afterAccept($invitation, $client);
        }
    }
}

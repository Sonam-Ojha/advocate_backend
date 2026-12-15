<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\RegisterUser;
use App\Enums\AuthMethod;
use App\Enums\OtpPurpose;
use App\Enums\PlatformRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\EmailRegisterRequest;
use App\Http\Requests\Auth\OtpRegisterRequest;
use App\Models\Client;
use App\Models\ClientInvitation;
use App\Models\User;
use App\Services\Account\EmailVerification;
use App\Services\Auth\AuthSession;
use App\Services\Otp\OtpService;
use App\Services\Platform\AppSettings;
use App\Services\Practice\ClientInvitations;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Self-registration for advocates and clients (never Super Admin).
 * A successful registration signs the new user in.
 *
 * Phase 18 (D6, KNOWN_ISSUES #186): a client may send `invitation_token` (the token of an advocate's client portal invitation link).
 * It is checked before the account is made (open, client record active and unlinked, the email or OTP-verified mobile number it was
 * sent to). When the registration OTP proved the invited number it is accepted in the same transaction, so the link is used once; an
 * email match is not proof of the mailbox (#196): the account is made, a verification code goes to the address and the client accepts
 * after verifying (`data.invitation.requires = email_verification`).
 *
 * Owner rule 2026-12-15: self-registration is for advocates only. A client registers only with a valid invitation from their
 * advocate (`client_invitation_required` otherwise), whether or not the console's client sign-up switch is on.
 */
class RegisterController extends Controller
{
    public function __construct(
        private readonly RegisterUser $register,
        private readonly AuthSession $session,
        private readonly ClientInvitations $invitations,
    ) {}

    /** POST /api/v1/auth/register/email */
    public function email(EmailRegisterRequest $request): JsonResponse
    {
        $role = PlatformRole::from($request->validated('role'));
        $this->ensureSurface($request, $role);
        $invitation = $this->invitation($request, $role, $request->validated('email'), null);
        $this->ensureOpen($role, $invitation);

        $user = $this->register->handle($role, [
            'name' => $request->validated('name'),
            'email' => $request->validated('email'),
            'password' => $request->validated('password'),
            'locale' => $request->validated('locale') ?? app()->getLocale(),
            'enrollment_number' => $request->validated('enrollment_number'),
            'bar_council' => $request->validated('bar_council'),
            'referral_code' => $this->referralCode($request),
        ]); // An email is never proof at registration: the invitation waits for the verified address.

        return $this->registered($request, $user, AuthMethod::Password, $invitation, null);
    }

    /** POST /api/v1/auth/register/mobile — after POST /auth/otp/send with purpose "register". */
    public function mobile(OtpRegisterRequest $request, OtpService $otp): JsonResponse
    {
        $role = PlatformRole::from($request->validated('role'));
        $this->ensureSurface($request, $role);
        $phone = $request->validated('phone');
        // The invitation is checked before the OTP is used up; the OTP then proves the number it was matched on.
        $invitation = $this->invitation($request, $role, $request->validated('email'), $phone);
        $this->ensureOpen($role, $invitation);

        if (! $otp->verify($phone, OtpPurpose::Register, $request->validated('code'))) {
            throw ValidationException::withMessages(['code' => [__('auth_api.otp_invalid')]]);
        }

        $client = null;
        $user = $this->register->handle($role, [
            // An advocate may sign up with the mobile number only: a placeholder name until the profile step.
            'name' => $request->validated('name') ?? __('auth_api.default_advocate_name'),
            'email' => $request->validated('email'),
            'phone' => $phone,
            'phone_verified' => true,
            'locale' => $request->validated('locale') ?? app()->getLocale(),
            'enrollment_number' => $request->validated('enrollment_number'),
            'bar_council' => $request->validated('bar_council'),
            'referral_code' => $this->referralCode($request),
        ], $invitation !== null && $this->invitations->provenAtRegistration($invitation, $phone) ? $this->claim($invitation, $client) : null);

        return $this->registered($request, $user, AuthMethod::Otp, $invitation, $client);
    }

    /**
     * Phase 17 (D13): optional platform referral code (`referral_code`, or `ref` as in the share link). Not validated on
     * purpose: a missing, malformed or unknown code never blocks registration and is ignored silently.
     */
    private function referralCode(Request $request): ?string
    {
        $code = $request->input('referral_code', $request->input('ref'));

        return is_string($code) ? mb_substr(trim($code), 0, 32) : null;
    }

    /** The invitation sent with a client registration (checked, nothing written), or null when none was sent. */
    private function invitation(Request $request, PlatformRole $role, ?string $email, ?string $phone): ?ClientInvitation
    {
        $token = $request->validated('invitation_token');
        if ($role !== PlatformRole::Client || ! is_string($token) || trim($token) === '') {
            return null;
        }

        return $this->invitations->forRegistration(trim($token), $email, $phone);
    }

    /**
    /** Clients register in the mobile app only (owner rule 2026-12-14, #198): refused before anything is made. */
    private function ensureSurface(Request $request, PlatformRole $role): void
    {
        if ($role === PlatformRole::Client && AuthSession::isWebRequest($request)) {
            ApiAbort::with(__('auth_api.client_app_only'), 'client_app_only', 403);
        }
    }

    private function ensureOpen(PlatformRole $role, ?ClientInvitation $invitation): void
    {
        $settings = app(AppSettings::class);
        if ($role === PlatformRole::Advocate && ! $settings->registrationOpen(PlatformRole::Advocate)) {
            ApiAbort::with(__('auth_api.advocate_registration_disabled'), 'advocate_registration_disabled', 403);
        }
        // Owner rule 2026-12-15: clients never self-register. A client account is made only from an advocate's case invitation
        // (checked above), whatever the console's client sign-up switch says.
        if ($role === PlatformRole::Client && $invitation === null) {
            ApiAbort::with(__('auth_api.client_invitation_required'), 'client_invitation_required', 403);
        }
    }

    /**
     * The first email verification code for an invited client (best effort: a refusal or a mail failure never fails the
     * registration; the client can ask for a code again).
     *
     * @return array<string, mixed>|null
     */
    private function sendEmailCode(User $user): ?array
    {
        try {
            return app(EmailVerification::class)->send($user);
        } catch (HttpResponseException) {
            return null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @return (\Closure(User): void)|null */
    private function claim(?ClientInvitation $invitation, ?Client &$client): ?\Closure
    {
        return $invitation === null ? null : function (User $user) use ($invitation, &$client): void {
            $client = $this->invitations->claim($user, $invitation);
        };
    }

    private function registered(Request $request, User $user, AuthMethod $method, ?ClientInvitation $invitation, ?Client $client): JsonResponse
    {
        $payload = $this->session->start($request, $user, $method, announceNewDevice: false, registration: true);
        if ($invitation !== null && $client !== null) {
            $this->invitations->afterAccept($invitation, $client);
            $payload['invitation'] = [
                'accepted' => true,
                'client_name' => $client->name,
                'cases_count' => $client->cases()->whereNull('cases.archived_at')->count(),
            ];
        } elseif ($invitation !== null) {
            $payload['invitation'] = ['accepted' => false, 'requires' => 'email_verification', 'email_verification' => $this->sendEmailCode($user)];
        }

        return ApiResponse::success($payload, __('auth_api.registered'), 201);
    }
}

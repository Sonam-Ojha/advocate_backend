<?php

namespace App\Services\Auth;

use App\Enums\AuthChannel;
use App\Enums\AuthEventType;
use App\Enums\AuthMethod;
use App\Enums\OtpPurpose;
use App\Models\AuthEvent;
use App\Models\OtpCode;
use App\Models\User;
use App\Services\Security\SecurityAlerts;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Records authentication events for Super Admin analytics
 * (docs/SUPER_ADMIN_REQUIREMENTS.md, section 6). The only writer of `auth_events`.
 *
 * Privacy rules, enforced here:
 *   - never an OTP code, password, token or reset link;
 *   - the phone number or email typed in is stored only as an HMAC
 *     (`identifier_hash`), enough to count unique identifiers, not to read them;
 *   - `properties` holds small flags only.
 *
 * Recording never breaks a sign-in: a failure to write is reported to the
 * error log (without the event's identifiers) and the request continues.
 */
class AuthEvents
{
    // Reasons for refused sign-ins (`reason` column).
    public const INVALID_CREDENTIALS = 'invalid_credentials';

    public const INVALID_CODE = 'invalid_code';

    public const ACCOUNT_INACTIVE = 'account_inactive';

    public const ADMIN_SIGN_IN_REQUIRED = 'admin_sign_in_required';

    public const NOT_ADMIN = 'not_admin';

    public const ADMIN_WEB_ONLY = 'admin_web_only';

    /** A client tried to sign in on the website (clients use the mobile app only, #198). */
    public const CLIENT_APP_ONLY = 'client_app_only';

    public const RATE_LIMITED = 'rate_limited';

    /** Phase 19: a wrong two-factor code at the console sign-in (after a correct password). */
    public const TWO_FACTOR_FAILED = 'two_factor_failed';

    // Reasons for OTP steps.
    public const WRONG_CODE = 'wrong_code';

    public const NO_ACTIVE_CODE = 'no_active_code';

    public const CODE_EXPIRED = 'code_expired';

    public const ATTEMPTS_EXCEEDED = 'attempts_exceeded';

    public const RESEND_COOLDOWN = 'resend_cooldown';

    public const HOURLY_LIMIT = 'hourly_limit';

    /** Keyed, one-way hash of a phone number or email (normalized first). */
    public static function identifierHash(string $kind, ?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $value = $kind === 'phone' ? (PhoneNumber::normalize($value) ?? $value) : mb_strtolower($value);

        return hash_hmac('sha256', $kind.'|'.$value, (string) config('app.key'));
    }

    public function loginSucceeded(User $user, AuthMethod $method, bool $admin = false, bool $registration = false): void
    {
        $event = $this->record(AuthEventType::LoginSucceeded, [
            'user_id' => $user->id,
            'method' => $method,
            'portal' => $admin ? 'admin' : 'user',
            'properties' => $registration ? ['registration' => true] : null,
        ]);
        // Phase 19 (D4): suspicious sign-in rules (never break the sign-in: SecurityAlerts catches its own failures).
        if ($event !== null) {
            app(SecurityAlerts::class)->afterSignIn($event, $user, $admin, $registration);
        }
    }

    /** @param  string|null  $identifier  the email or phone typed in (hashed before storing) */
    public function loginFailed(AuthMethod $method, string $reason, ?User $user = null, ?string $identifier = null, bool $admin = false): void
    {
        $event = $this->record(AuthEventType::LoginFailed, [
            'user_id' => $user?->id,
            'method' => $method,
            'portal' => $admin ? 'admin' : 'user',
            'reason' => $reason,
            'identifier_hash' => self::identifierHash($method === AuthMethod::Otp ? 'phone' : 'email', $identifier),
        ]);
        if ($event !== null) {
            app(SecurityAlerts::class)->afterFailure($event);
        }
    }

    public function otpRequested(string $phone, OtpPurpose $purpose, string $trackingId, bool $resend, bool $delivered): void
    {
        $this->record(AuthEventType::OtpRequested, [
            'user_id' => $this->userIdForPhone($phone),
            'method' => AuthMethod::Otp,
            'otp_purpose' => $purpose,
            'otp_tracking_id' => $trackingId,
            'identifier_hash' => self::identifierHash('phone', $phone),
            // delivered=false: a login code for a number without an active account (nothing is sent).
            'properties' => ['resend' => $resend, 'delivered' => $delivered],
        ]);
    }

    public function otpThrottled(?string $phone, ?OtpPurpose $purpose, string $reason): void
    {
        $this->record(AuthEventType::OtpThrottled, [
            'user_id' => $phone ? $this->userIdForPhone($phone) : null,
            'method' => AuthMethod::Otp,
            'otp_purpose' => $purpose,
            'reason' => $reason,
            'identifier_hash' => self::identifierHash('phone', $phone),
        ]);
    }

    public function otpVerified(string $phone, OtpPurpose $purpose, ?string $trackingId): void
    {
        $this->record(AuthEventType::OtpVerified, [
            'user_id' => $this->userIdForPhone($phone),
            'method' => AuthMethod::Otp,
            'otp_purpose' => $purpose,
            'otp_tracking_id' => $trackingId,
            'identifier_hash' => self::identifierHash('phone', $phone),
        ]);
    }

    public function otpVerificationFailed(string $phone, OtpPurpose $purpose, string $reason, ?string $trackingId): void
    {
        $this->record(AuthEventType::OtpVerificationFailed, [
            'user_id' => $this->userIdForPhone($phone),
            'method' => AuthMethod::Otp,
            'otp_purpose' => $purpose,
            'otp_tracking_id' => $trackingId,
            'reason' => $reason,
            'identifier_hash' => self::identifierHash('phone', $phone),
        ]);
    }

    /** Called by legalworkspace:record-otp-expiries (no request: no IP or channel). */
    public function otpExpired(OtpCode $code): void
    {
        $this->record(AuthEventType::OtpExpired, [
            'user_id' => $this->userIdForPhone($code->phone),
            'method' => AuthMethod::Otp,
            'otp_purpose' => $code->purpose,
            'otp_tracking_id' => $code->tracking_id,
            'identifier_hash' => self::identifierHash('phone', $code->phone),
            'occurred_at' => $code->expires_at,
        ], withRequest: false);
    }

    /**
     * A route rate limit (HTTP 429) refused a sign-in or code request before it
     * reached the controller. Called from the exception renderer (bootstrap/app.php).
     */
    public function throttled(Request $request): void
    {
        match ($request->route()?->getName()) {
            'api.v1.auth.login' => $this->loginFailed(AuthMethod::Password, self::RATE_LIMITED, identifier: (string) $request->input('email')),
            'api.v1.auth.admin.login' => $this->loginFailed(AuthMethod::Password, self::RATE_LIMITED, identifier: (string) $request->input('email'), admin: true),
            'api.v1.auth.otp.login' => $this->loginFailed(AuthMethod::Otp, self::RATE_LIMITED, identifier: (string) $request->input('phone')),
            'api.v1.auth.otp.send' => $this->otpThrottled((string) $request->input('phone'), OtpPurpose::tryFrom((string) $request->input('purpose')), self::RATE_LIMITED),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $attributes */
    private function record(AuthEventType $type, array $attributes, bool $withRequest = true): ?AuthEvent
    {
        try {
            $request = $withRequest && app()->bound('request') ? app('request') : null;

            return AuthEvent::create([
                ...$attributes,
                'type' => $type,
                'channel' => $request ? (AuthSession::isWebRequest($request) ? AuthChannel::Web : AuthChannel::App) : null,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) ?: null : null,
                'occurred_at' => $attributes['occurred_at'] ?? Carbon::now(),
            ]);
        } catch (Throwable $e) {
            report(new \RuntimeException('Could not record auth event '.$type->value.': '.$e->getMessage()));

            return null;
        }
    }

    private function userIdForPhone(string $phone): ?int
    {
        return User::query()->where('phone', PhoneNumber::normalize($phone) ?? $phone)->value('id');
    }
}

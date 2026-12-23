<?php

namespace App\Services\Otp;

use App\Contracts\OtpSender;
use App\Enums\OtpPurpose;
use App\Models\OtpCode;
use App\Services\Auth\AuthEvents;
use App\Services\Sms\SmsDeliveries;
use App\Support\Api\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Issues and verifies one-time passwords.
 *
 * - Codes are random, stored as an HMAC-SHA256 keyed with APP_KEY.
 * - A new code replaces any unused code for the same phone + purpose.
 * - Resend cooldown, hourly limit, expiry and a maximum number of wrong
 *   attempts are enforced here (in addition to route rate limiting).
 * - Every request, delivery and verification is tracked for Super Admin
 *   analytics (AuthEvents, SmsDeliveries), never with the code itself. Each
 *   code carries a `tracking_id` and, once closed, an `outcome`.
 */
class OtpService
{
    public function __construct(
        private readonly OtpSender $sender,
        private readonly AuthEvents $events,
        private readonly SmsDeliveries $deliveries,
    ) {}

    /**
     * @param  bool  $deliver  false when the request must look successful without
     *                         sending anything (e.g. login for an unknown number).
     * @return array{expires_in: int, resend_in: int, test_code: string|null}
     */
    public function issue(string $phone, OtpPurpose $purpose, string $locale, ?string $ip, bool $deliver = true): array
    {
        $config = config('legalworkspace.auth.otp');
        $cooldown = (int) $config['resend_cooldown_seconds'];
        $ttl = (int) $config['ttl_minutes'] * 60;

        $latest = OtpCode::query()
            ->where('phone', $phone)
            ->where('purpose', $purpose->value)
            ->latest('id')
            ->first();

        if ($latest && $latest->created_at->diffInSeconds(now()) < $cooldown) {
            $wait = (int) ceil($cooldown - $latest->created_at->diffInSeconds(now()));
            $this->events->otpThrottled($phone, $purpose, AuthEvents::RESEND_COOLDOWN);
            $this->throttled($wait);
        }

        $maxPerHour = (int) $config['max_per_hour'];
        $window = OtpCode::query()
            ->where('phone', $phone)
            ->where('created_at', '>', now()->subHour()); // a code exactly one hour old has left the window
        $recent = (clone $window)->count();

        if ($recent >= $maxPerHour) {
            // The next code is allowed once enough codes have left the one-hour
            // window; report that real wait instead of a flat hour.
            $freesAt = Carbon::parse((clone $window)->orderBy('created_at')->skip($recent - $maxPerHour)->value('created_at'))->addHour();
            $this->events->otpThrottled($phone, $purpose, AuthEvents::HOURLY_LIMIT);
            $this->throttled(max(1, (int) ceil(now()->diffInSeconds($freesAt))));
        }

        // Rows are written even when nothing is delivered, so cooldown and
        // hourly limits behave identically for known and unknown numbers.
        $code = $this->generate((int) $config['length']);
        $trackingId = (string) Str::uuid();

        // A resend replaces a code that could still have been used.
        $demoCode = $this->exposesTestCode($phone) ? $code : null; // demo mode only: also kept readable in otp_codes.demo_code
        $resend = DB::transaction(function () use ($phone, $purpose, $code, $ttl, $ip, $trackingId, $demoCode) {
            $open = OtpCode::query()
                ->where('phone', $phone)
                ->where('purpose', $purpose->value)
                ->whereNull('consumed_at');
            $resend = (clone $open)->where('expires_at', '>', now())->exists();
            // Codes that already expired keep consumed_at empty and are closed as "expired" by
            // legalworkspace:record-otp-expiries; only still-valid ones are superseded here.
            (clone $open)->where('expires_at', '>', now())->update(['consumed_at' => now(), 'outcome' => 'superseded']);

            OtpCode::create([
                'tracking_id' => $trackingId,
                'phone' => $phone,
                'purpose' => $purpose,
                'code_hash' => $this->hash($phone, $code),
                'demo_code' => $demoCode,
                'expires_at' => Carbon::now()->addSeconds($ttl),
                'ip_address' => $ip,
            ]);

            return $resend;
        });

        $this->events->otpRequested($phone, $purpose, $trackingId, $resend, $deliver);

        // Demo numbers read the code on the sign-in screen; there is nothing to send.
        if ($deliver && ! $this->isDemoPhone($phone)) {
            try {
                $result = $this->sender->send($phone, $code, $purpose, $locale);
            } catch (OtpDeliveryException $e) {
                $this->deliveries->recordOtpFailure($phone, $purpose, $trackingId, (string) config('legalworkspace.auth.otp.driver'), $e->errorCode);

                throw $e;
            }
            $this->deliveries->recordOtp($phone, $purpose, $trackingId, $result);
        }

        return [
            'expires_in' => $ttl,
            'resend_in' => $cooldown,
            'test_code' => $deliver && $this->exposesTestCode($phone) ? $code : null,
        ];
    }

    /**
     * Verifies and consumes a code. Returns false for wrong, expired, used
     * or exhausted codes (callers report one generic error).
     */
    public function verify(string $phone, OtpPurpose $purpose, string $code): bool
    {
        /** @var array{0: string|null, 1: string|null} $result [failure reason or null, tracking id] */
        $result = DB::transaction(function () use ($phone, $purpose, $code) {
            $otp = OtpCode::query()
                ->where('phone', $phone)
                ->where('purpose', $purpose->value)
                ->usable()
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if (! $otp) {
                $latest = OtpCode::query()->where('phone', $phone)->where('purpose', $purpose->value)->latest('id')->first();
                $expired = $latest && $latest->consumed_at === null && $latest->expires_at->isPast();

                return [$expired ? AuthEvents::CODE_EXPIRED : AuthEvents::NO_ACTIVE_CODE, $latest?->tracking_id];
            }

            if ($otp->attempts >= (int) config('legalworkspace.auth.otp.max_attempts')) {
                $otp->update(['consumed_at' => now(), 'outcome' => 'attempts_exceeded']);

                return [AuthEvents::ATTEMPTS_EXCEEDED, $otp->tracking_id];
            }

            if (! hash_equals($otp->code_hash, $this->hash($phone, $code))) {
                $otp->increment('attempts');

                return [AuthEvents::WRONG_CODE, $otp->tracking_id];
            }

            $otp->update(['consumed_at' => now(), 'outcome' => 'verified']);

            return [null, $otp->tracking_id];
        });

        [$failure, $trackingId] = $result;
        if ($failure === null) {
            $this->events->otpVerified($phone, $purpose, $trackingId);

            return true;
        }
        $this->events->otpVerificationFailed($phone, $purpose, $failure, $trackingId);

        return false;
    }

    /**
     * Whether the code for this number may be returned to the client: local / testing with
     * AUTH_OTP_EXPOSE_TEST_CODE, or a number listed in AUTH_OTP_DEMO_PHONES (any environment).
     */
    public function exposesTestCode(string $phone): bool
    {
        if ($this->isDemoPhone($phone)) {
            return true;
        }

        return $this->sender->isTestAdapter()
            && (bool) config('legalworkspace.auth.otp.expose_test_code')
            && app()->environment(['local', 'testing']);
    }

    /** The team's own demo numbers; only until a real SMS provider is configured. */
    private function isDemoPhone(string $phone): bool
    {
        return $this->sender->isTestAdapter()
            && in_array($phone, (array) config('legalworkspace.auth.otp.demo_phones', []), true);
    }

    public function usesTestAdapter(): bool
    {
        return $this->sender->isTestAdapter();
    }

    private function generate(int $length): string
    {
        $length = max(4, min(8, $length));

        return str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }

    private function throttled(int $seconds): never
    {
        throw new HttpResponseException(ApiResponse::error(
            __('auth_api.otp_throttled', ['seconds' => $seconds]),
            'otp_throttled',
            429,
            headers: ['Retry-After' => (string) $seconds],
        ));
    }
}

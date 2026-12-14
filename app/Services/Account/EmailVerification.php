<?php

namespace App\Services\Account;

use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Notifications\Account\EmailVerificationCodeMail;
use App\Support\Api\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Proves that a user owns their email address with a one-time code
 * (Phase 09). Uses the OTP limits from config('legalworkspace.auth.otp'):
 * TTL, attempts, resend cooldown and codes per hour. Only an HMAC of the code
 * is stored. The code is never written to a log: with the "log" or "array"
 * mailer no mail is sent (delivery "pending_provider"); the code is returned
 * as `test_code` only where test codes are allowed (local / testing with
 * AUTH_OTP_EXPOSE_TEST_CODE). A verified email lets chamber invitations sent
 * to that address reach the user.
 */
class EmailVerification
{
    /**
     * @return array{delivery: string, expires_at: string, resend_after: int, test_code?: string}
     */
    public function send(User $user): array
    {
        $email = $this->emailOf($user);
        $config = (array) config('legalworkspace.auth.otp');
        $cooldown = (int) ($config['resend_cooldown_seconds'] ?? 60);

        $latest = EmailVerificationCode::query()->where('user_id', $user->id)->latest('id')->first();
        if ($latest !== null && $latest->created_at->diffInSeconds(now()) < $cooldown) {
            $retry = (int) ceil($cooldown - $latest->created_at->diffInSeconds(now()));
            $this->fail(__('auth_api.email_code_cooldown', ['seconds' => $retry]), 'email_code_cooldown', 429, ['retry_after' => $retry]);
        }
        $sentLastHour = EmailVerificationCode::query()->where('user_id', $user->id)->where('created_at', '>=', now()->subHour())->count();
        if ($sentLastHour >= (int) ($config['max_per_hour'] ?? 5)) {
            $this->fail(__('auth_api.email_code_limit'), 'email_code_limit', 429);
        }

        $length = max(4, min(8, (int) ($config['length'] ?? 6)));
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $ttl = (int) ($config['ttl_minutes'] ?? 10);

        $record = DB::transaction(function () use ($user, $email, $code, $ttl) {
            EmailVerificationCode::query()->where('user_id', $user->id)->whereNull('consumed_at')->update(['expires_at' => now()]);

            return EmailVerificationCode::query()->create([
                'user_id' => $user->id,
                'email' => $email,
                'code_hash' => $this->hash($user, $email, $code),
                'expires_at' => now()->addMinutes($ttl),
                'created_at' => now(),
            ]);
        });

        $delivery = 'pending_provider';
        if ($this->mailConfigured()) {
            Notification::route('mail', $email)->notify(new EmailVerificationCodeMail($code, $ttl, $user->preferred_locale ?: config('app.locale')));
            $delivery = 'sent';
        }

        return [
            'delivery' => $delivery,
            'expires_at' => $record->expires_at->toIso8601String(),
            'resend_after' => $cooldown,
            ...($this->exposesTestCode() ? ['test_code' => $code] : []),
        ];
    }

    public function verify(User $user, string $code): User
    {
        $email = $this->emailOf($user);
        $record = EmailVerificationCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($record === null || $record->email !== $email) {
            throw ValidationException::withMessages(['code' => __('auth_api.email_code_expired')]);
        }
        // #199 (Phase 19, D12): the attempt is counted in one conditional update before the comparison, so parallel requests
        // can neither pass the attempts limit nor use one code twice (same pattern as PasswordResetCodes).
        $counted = EmailVerificationCode::query()->whereKey($record->id)->whereNull('consumed_at')
            ->where('attempts', '<', (int) config('legalworkspace.auth.otp.max_attempts', 5))
            ->increment('attempts');
        if ($counted === 0) {
            throw ValidationException::withMessages(['code' => __('auth_api.email_code_attempts')]);
        }
        if (! hash_equals($record->code_hash, $this->hash($user, $email, trim($code)))) {
            throw ValidationException::withMessages(['code' => __('auth_api.email_code_invalid')]);
        }

        DB::transaction(function () use ($user, $record) {
            $claimed = EmailVerificationCode::query()->whereKey($record->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            if ($claimed === 0) {
                throw ValidationException::withMessages(['code' => __('auth_api.email_code_expired')]);
            }
            $user->forceFill(['email_verified_at' => now()])->save();
        });

        return $user->refresh();
    }

    /** Whether a mailer that really delivers is configured (not log / array). */
    public function mailConfigured(): bool
    {
        $mailer = (string) config('mail.default');

        return ! in_array(config("mail.mailers.{$mailer}.transport", $mailer), ['log', 'array'], true);
    }

    public function exposesTestCode(): bool
    {
        return ! $this->mailConfigured()
            && (bool) config('legalworkspace.auth.otp.expose_test_code')
            && app()->environment(['local', 'testing']);
    }

    private function emailOf(User $user): string
    {
        if ($user->email === null || $user->email === '') {
            $this->fail(__('auth_api.email_missing'), 'email_missing', 422);
        }
        if ($user->email_verified_at !== null) {
            $this->fail(__('auth_api.email_already_verified'), 'email_already_verified', 422);
        }

        return mb_strtolower($user->email);
    }

    private function hash(User $user, string $email, string $code): string
    {
        return hash_hmac('sha256', 'email|'.$user->id.'|'.$email.'|'.$code, (string) config('app.key'));
    }

    /** @param  array<string, mixed>|null  $meta */
    private function fail(string $message, string $code, int $status, ?array $meta = null): never
    {
        throw new HttpResponseException(ApiResponse::error($message, $code, $status, null, [], $meta));
    }
}

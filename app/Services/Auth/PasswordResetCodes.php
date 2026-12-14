<?php

namespace App\Services\Auth;

use App\Enums\PlatformRole;
use App\Models\PasswordResetCode;
use App\Models\User;
use App\Notifications\Account\PasswordChangedNotification;
use App\Notifications\Account\PasswordResetCodeMail;
use App\Services\Account\EmailVerification;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Password reset with a one-time code entered in the mobile app (owner rule 2026-12-14, KNOWN_ISSUES #198): clients recover their
 * account in the app only, so they never get a link to the website; advocates asking from the app get a code too. Super Admins and
 * advocates asking from the website keep the emailed link (`Password::sendResetLink`). Same limits as the other codes
 * (`legalworkspace.auth.otp`: TTL, attempts, resend cooldown, codes per hour); only an HMAC of the code is stored, and the code is
 * mailed only through a mailer that delivers (never the log mailer). `test_code` comes back only where test codes are allowed
 * (`EmailVerification::exposesTestCode()`: local / testing, log mailer, AUTH_OTP_EXPOSE_TEST_CODE).
 */
class PasswordResetCodes
{
    public function __construct(private readonly EmailVerification $emails) {}

    /** Whether this account gets a code (app) rather than a link to the website's reset page. */
    public function wantsCode(User $user, Request $request): bool
    {
        if ($user->hasRole(PlatformRole::SuperAdmin->value)) {
            return false;
        }
        if ($user->hasRole(PlatformRole::Client->value)) {
            return true;
        }

        return ! AuthSession::isWebRequest($request);
    }

    /**
     * Sends a new code (earlier codes stop working). Within the resend cooldown and past the hourly limit it sends nothing and the
     * caller answers as usual, and a mail failure is reported, not returned: the answer never shows whether the account exists.
     *
     * @return array{test_code?: string}
     */
    public function send(User $user): array
    {
        $config = (array) config('legalworkspace.auth.otp');
        $cooldown = (int) ($config['resend_cooldown_seconds'] ?? 60);

        $latest = PasswordResetCode::query()->where('user_id', $user->id)->latest('id')->first();
        if ($latest !== null && $latest->created_at->diffInSeconds(now()) < $cooldown) {
            return [];
        }
        $sentLastHour = PasswordResetCode::query()->where('user_id', $user->id)->where('created_at', '>=', now()->subHour())->count();
        if ($sentLastHour >= (int) ($config['max_per_hour'] ?? 5)) {
            return [];
        }

        $length = max(4, min(8, (int) ($config['length'] ?? 6)));
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);
        $ttl = (int) ($config['ttl_minutes'] ?? 10);

        DB::transaction(function () use ($user, $code, $ttl) {
            PasswordResetCode::query()->where('user_id', $user->id)->whereNull('consumed_at')->update(['expires_at' => now()]);
            PasswordResetCode::query()->create([
                'user_id' => $user->id,
                'code_hash' => $this->hash($user, $code),
                'expires_at' => now()->addMinutes($ttl),
                'created_at' => now(),
            ]);
        });

        if ($this->emails->mailConfigured()) {
            try {
                Notification::route('mail', (string) $user->email)
                    ->notify(new PasswordResetCodeMail($code, $ttl, $user->preferred_locale ?: (string) config('app.locale')));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $this->emails->exposesTestCode() ? ['test_code' => $code] : [];
    }

    /**
     * Sets the new password when the code matches, then signs the user out everywhere (tokens revoked; web sessions end because the
     * password hash changed). Unknown email, no code, an expired, used or wrong code and too many attempts all get the same answer.
     * The attempt is counted before the comparison in one conditional update, and the code is claimed the same way, so parallel
     * requests can neither pass the attempts limit nor use one code twice.
     */
    public function reset(string $email, string $code, string $password): User
    {
        $user = User::query()->where('email', $email)->first();
        $record = $user === null ? null : PasswordResetCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        $refused = fn () => ValidationException::withMessages(['code' => [__('auth_api.reset_code_invalid')]]);
        if ($user === null || $record === null) {
            throw $refused();
        }
        $counted = PasswordResetCode::query()->whereKey($record->id)->whereNull('consumed_at')
            ->where('attempts', '<', (int) config('legalworkspace.auth.otp.max_attempts', 5))
            ->increment('attempts');
        if ($counted === 0 || ! hash_equals($record->code_hash, $this->hash($user, trim($code)))) {
            throw $refused();
        }

        DB::transaction(function () use ($user, $record, $password, $refused) {
            $claimed = PasswordResetCode::query()->whereKey($record->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            if ($claimed === 0) {
                throw $refused();
            }
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete();
            // Phase 19 (D3): every website session ends too.
            app(UserSessions::class)->endAll($user, UserSessions::PASSWORD_RESET);
        });

        $user->notify(new PasswordChangedNotification(viaReset: true));
        event(new PasswordReset($user));

        return $user;
    }

    private function hash(User $user, string $code): string
    {
        return hash_hmac('sha256', 'password-reset|'.$user->id.'|'.$code, (string) config('app.key'));
    }
}

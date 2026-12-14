<?php

namespace App\Services\Admin\TwoFactor;

use App\Enums\AuthMethod;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminAudit;
use App\Services\Auth\AuthEvents;
use App\Services\Auth\UserSessions;
use App\Services\Security\SecurityAlerts;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Two-factor authentication of console admins (Phase 19, D1, D2). The only writer of the `two_factor_*` columns of
 * `platform_admins`. TOTP codes (Totp) with the last used step stored against replay, ten single-use recovery codes stored as
 * SHA-256 hashes, wrong codes counted in a row (the threshold raises `admin_two_factor_failures`, D4).
 *
 * Mandatory for every admin, the Owner Admin included: `required()` is false only when `legalworkspace.admin.two_factor.required`
 * is false **and** the app runs in local / testing. An admin who has confirmed a secret is always asked for a code.
 * The console session flag (AdminSession::start) is set only after `confirm()` or `verify()` succeeded.
 */
class TwoFactor
{
    public function __construct(
        private readonly Totp $totp,
        private readonly RecoveryCodes $recovery,
        private readonly AdminAccess $access,
        private readonly AdminAudit $audit,
        private readonly AuthEvents $events,
        private readonly SecurityAlerts $alerts,
        private readonly UserSessions $sessions,
    ) {}

    public function required(): bool
    {
        if ((bool) config('legalworkspace.admin.two_factor.required', true)) {
            return true;
        }

        return ! app()->environment(['local', 'testing']);
    }

    /** Whether this account must pass two-factor before the console opens (false for people without admin access). */
    public function appliesTo(User $user): bool
    {
        $admin = $this->access->for($user);

        return $admin !== null && ($this->required() || $admin->hasTwoFactor());
    }

    /** @return array{required: bool, enabled: bool, confirmed_at: ?string, recovery_codes_left: int} */
    public function state(PlatformAdmin $admin): array
    {
        return [
            'required' => $this->required(),
            'enabled' => $admin->hasTwoFactor(),
            'confirmed_at' => $admin->two_factor_confirmed_at?->toIso8601String(),
            'recovery_codes_left' => $admin->hasTwoFactor() ? count((array) $admin->two_factor_recovery_codes) : 0,
        ];
    }

    /**
     * Starts (or restarts) setting up: a new secret kept unconfirmed until `confirm()`. Refused once two-factor is on, so a
     * session that has only the password can never replace a confirmed secret.
     *
     * @return array{secret: string, otpauth_uri: string, issuer: string, account: string}
     */
    public function beginSetup(PlatformAdmin $admin, User $user): array
    {
        if ($admin->hasTwoFactor()) {
            ApiAbort::with(__('security.errors.two_factor_already_enabled'), 'two_factor_already_enabled', 409);
        }
        $secret = $this->totp->secret();
        $admin->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
        ])->save();
        $issuer = (string) config('legalworkspace.admin.two_factor.issuer');
        $account = (string) ($user->email ?? $user->name);

        return ['secret' => $secret, 'otpauth_uri' => $this->totp->uri($secret, $issuer, $account), 'issuer' => $issuer, 'account' => $account];
    }

    /**
     * Confirms the secret with a first code; returns the recovery codes (shown once).
     *
     * @return list<string>
     */
    public function confirm(PlatformAdmin $admin, User $user, string $code, Request $request): array
    {
        if ($admin->hasTwoFactor()) {
            ApiAbort::with(__('security.errors.two_factor_already_enabled'), 'two_factor_already_enabled', 409);
        }
        if ($admin->two_factor_secret === null) {
            ApiAbort::with(__('security.errors.two_factor_setup_missing'), 'two_factor_setup_missing', 409);
        }
        $step = $this->totp->verify((string) $admin->two_factor_secret, $code);
        if ($step === null) {
            $this->failed($admin, $user, $request);
        }
        $codes = $this->recovery->generate((int) config('legalworkspace.admin.two_factor.recovery_codes', 10));
        $admin->forceFill([
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
            'two_factor_recovery_codes' => $this->recovery->hashAll($codes),
            'two_factor_failures' => 0,
        ])->save();
        $this->audit->record('admin.two_factor.enabled', 'admins', ['type' => 'user', 'uuid' => $user->uuid], actor: $user);

        return $codes;
    }

    /** Checks a code from the authenticator app or a recovery code; returns `totp` or `recovery`. */
    public function verify(PlatformAdmin $admin, User $user, ?string $code, ?string $recoveryCode, Request $request): string
    {
        if (! $admin->hasTwoFactor()) {
            ApiAbort::with(__('security.errors.two_factor_setup_required'), 'two_factor_setup_required', 403);
        }
        if ($recoveryCode !== null && $recoveryCode !== '') {
            if (! $this->useRecoveryCode($admin, $recoveryCode)) {
                $this->failed($admin, $user, $request);
            }
            $this->audit->record('admin.two_factor.recovery_code_used', 'admins', ['type' => 'user', 'uuid' => $user->uuid],
                after: ['recovery_codes_left' => count((array) $admin->refresh()->two_factor_recovery_codes)], actor: $user);

            return 'recovery';
        }
        // Too many wrong codes in a row: authenticator codes are refused (a recovery code or a reset unlocks), so codes cannot be
        // guessed slowly over days from changing networks (review M1, Phase 19).
        if ((int) $admin->two_factor_failures >= (int) config('legalworkspace.admin.two_factor.lock_after_failures', 10)) {
            $this->events->loginFailed(AuthMethod::Password, AuthEvents::TWO_FACTOR_FAILED, $user, admin: true);
            $message = __('security.errors.two_factor_locked');

            throw new HttpResponseException(ApiResponse::error($message, 'two_factor_locked', 423, ['code' => [$message]]));
        }
        $step = $this->totp->verify((string) $admin->two_factor_secret, (string) $code, $admin->two_factor_last_step);
        // Claim the step in one conditional update: two requests with the same code cannot both pass (replay).
        $claimed = $step === null ? 0 : PlatformAdmin::query()->whereKey($admin->id)
            ->where(fn ($q) => $q->whereNull('two_factor_last_step')->orWhere('two_factor_last_step', '<', $step))
            ->update(['two_factor_last_step' => $step, 'two_factor_failures' => 0]);
        if ($claimed === 0) {
            $this->failed($admin, $user, $request);
        }
        $admin->refresh();

        return 'totp';
    }

    /** New recovery codes (the old ones stop working); shown once. @return list<string> */
    public function regenerateRecoveryCodes(PlatformAdmin $admin, User $user): array
    {
        if (! $admin->hasTwoFactor()) {
            ApiAbort::with(__('security.errors.two_factor_setup_required'), 'two_factor_setup_required', 409);
        }
        $codes = $this->recovery->generate((int) config('legalworkspace.admin.two_factor.recovery_codes', 10));
        $admin->forceFill(['two_factor_recovery_codes' => $this->recovery->hashAll($codes)])->save();
        $this->audit->record('admin.two_factor.recovery_codes_regenerated', 'admins', ['type' => 'user', 'uuid' => $user->uuid], actor: $user);

        return $codes;
    }

    /**
     * Removes the admin's two-factor (lost device): they set it up again at their next console sign-in. Their website sessions
     * end so that sign-in happens now. $actor null = the server command.
     */
    public function reset(PlatformAdmin $admin, ?User $actor, string $reason): void
    {
        $admin->forceFill([
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_last_step' => null,
            'two_factor_failures' => 0,
        ])->save();
        $ended = $admin->user === null ? 0 : $this->sessions->endAll($admin->user, UserSessions::TWO_FACTOR_RESET);
        $this->access->forget();
        $this->audit->record('admins.two_factor_reset', 'admins', ['type' => 'admin', 'uuid' => (string) $admin->uuid],
            after: ['two_factor' => 'reset', 'sessions_ended' => $ended], reason: $reason, actor: $actor);
    }

    private function useRecoveryCode(PlatformAdmin $admin, string $code): bool
    {
        if (! $this->recovery->looksLikeCode($code)) {
            return false;
        }
        $hash = $this->recovery->hash($code);

        return DB::transaction(function () use ($admin, $hash) {
            $row = PlatformAdmin::query()->whereKey($admin->id)->lockForUpdate()->first();
            $hashes = array_values((array) $row?->two_factor_recovery_codes);
            foreach ($hashes as $i => $stored) {
                if (is_string($stored) && hash_equals($stored, $hash)) {
                    unset($hashes[$i]);
                    $row->forceFill(['two_factor_recovery_codes' => array_values($hashes), 'two_factor_failures' => 0])->save();

                    return true;
                }
            }

            return false;
        });
    }

    /** A wrong code: counted in a row (the threshold raises an alert), recorded as a failed sign-in, then refused (422). */
    private function failed(PlatformAdmin $admin, User $user, Request $request): never
    {
        PlatformAdmin::query()->whereKey($admin->id)->where('two_factor_failures', '<', 10000)->increment('two_factor_failures');
        $failures = (int) PlatformAdmin::query()->whereKey($admin->id)->value('two_factor_failures');
        $this->events->loginFailed(AuthMethod::Password, AuthEvents::TWO_FACTOR_FAILED, $user, admin: true);
        $this->alerts->twoFactorFailures($user, $failures, $request->ip(), $request->userAgent());
        $message = __('security.errors.two_factor_invalid_code');

        throw new HttpResponseException(ApiResponse::error($message, 'two_factor_invalid_code', 422, ['code' => [$message]]));
    }
}

<?php

namespace App\Services\Admin;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Services\Admin\TwoFactor\TwoFactor;
use App\Services\Auth\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * The separate admin session (Phase 16, D3; Phase 19, D2). A web cookie session only — never a mobile token.
 *
 *  - `pending()`: the admin sign-in checked the password; the console is not open yet. The two-factor routes (`admin:pending`)
 *    accept this state for `legalworkspace.admin.two_factor.pending_minutes`. A pure Super Admin account (no advocate / client
 *    role) can only get a website session from the admin sign-in, so its signed-in session always counts as pending.
 *  - `start()`: the console is open (the flag). Set **only after two-factor** (TwoFactor::confirm / verify), or right after the
 *    password where two-factor does not apply (local / testing with `required` off and no secret). Accounts that are also
 *    advocates or clients lose the flag after `legalworkspace.admin.session_idle_minutes` without admin activity; their
 *    ordinary session is not affected.
 * Sensitive actions also need the password again within `legalworkspace.admin.reauth_minutes`.
 */
class AdminSession
{
    private const FLAG = 'admin_session';

    private const PENDING = 'admin_pending';

    private const REAUTH = 'admin_reauth_at';

    public function __construct(
        private readonly TwoFactor $twoFactor,
        private readonly UserSessions $sessions,
        private readonly AdminAccess $access,
    ) {}

    /** After the password at the admin sign-in, before the two-factor code (also counts as a fresh re-authentication). */
    public function pending(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $now = now()->getTimestamp();
        $request->session()->forget(self::FLAG);
        $request->session()->put(self::PENDING, ['user' => $user->uuid, 'at' => $now]);
        $request->session()->put(self::REAUTH, $now);
    }

    /** Opens the console in this session: only after two-factor (or where it does not apply). */
    public function start(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $now = now()->getTimestamp();
        $request->session()->forget(self::PENDING);
        $request->session()->put(self::FLAG, ['user' => $user->uuid, 'last' => $now]);
        if (! $request->session()->has(self::REAUTH)) {
            $request->session()->put(self::REAUTH, $now);
        }
        $this->sessions->markAdminStarted($request, $user);
    }

    public function end(Request $request): void
    {
        if ($request->hasSession()) {
            $this->sessions->markAdminEnded($request);
            $request->session()->forget([self::FLAG, self::PENDING, self::REAUTH]);
        }
    }

    /** True when the console is open for the user in this session; refreshes the idle timer unless $touch is false. */
    public function valid(Request $request, User $user, bool $touch = true): bool
    {
        $idles = $this->needsFlag($user);
        if (! $idles && ! $this->twoFactor->appliesTo($user)) {
            return true; // a pure Super Admin where two-factor is off (local / testing only)
        }
        if (! $request->hasSession()) {
            return false;
        }
        $flag = $request->session()->get(self::FLAG);
        if (! is_array($flag)) {
            return false;
        }
        $idle = max(1, (int) config('legalworkspace.admin.session_idle_minutes', 30)) * 60;
        if (($flag['user'] ?? null) !== $user->uuid || ($idles && now()->getTimestamp() - (int) ($flag['last'] ?? 0) > $idle)) {
            if ($touch) {
                $this->end($request);
            }

            return false;
        }
        if ($touch) {
            $request->session()->put(self::FLAG, ['user' => $user->uuid, 'last' => now()->getTimestamp()]);
        }

        return true;
    }

    /** The password was checked in this session and the two-factor step is open (see the class comment). */
    public function isPending(Request $request, User $user): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        if (! $this->needsFlag($user)) {
            return true;
        }
        $pending = $request->session()->get(self::PENDING);
        $ttl = max(1, (int) config('legalworkspace.admin.two_factor.pending_minutes', 10)) * 60;

        return is_array($pending) && ($pending['user'] ?? null) === $user->uuid && now()->getTimestamp() - (int) ($pending['at'] ?? 0) <= $ttl;
    }

    /**
     * Two-factor state for `auth/me` (`data.admin.two_factor`) and `GET admin/session`: whether it is required for this
     * account, whether a secret is confirmed, and whether it was passed in this session (the console is open).
     *
     * @return array{required: bool, enabled: bool, passed: bool, pending: bool, recovery_codes_left: int}|null
     */
    public function twoFactorState(Request $request, User $user): ?array
    {
        $admin = $this->access->for($user);
        if ($admin === null) {
            return null;
        }
        $state = $this->twoFactor->state($admin);
        $applies = $this->twoFactor->appliesTo($user);
        $open = $this->valid($request, $user, touch: false);

        return [
            'required' => $applies,
            'enabled' => $state['enabled'],
            'passed' => $open,
            'pending' => ! $open && $applies && $this->isPending($request, $user),
            'recovery_codes_left' => $state['recovery_codes_left'],
        ];
    }

    /** Accounts that sign in elsewhere too must enter the console through the admin sign-in (and lose the flag when idle). */
    public function needsFlag(User $user): bool
    {
        return $user->hasAnyRole([PlatformRole::Advocate->value, PlatformRole::Client->value]);
    }

    public function reauthenticate(Request $request, User $user, string $password): bool
    {
        if (! $user->hasPassword() || ! Hash::check($password, (string) $user->getAuthPassword())) {
            return false;
        }
        if ($request->hasSession()) {
            $request->session()->put(self::REAUTH, now()->getTimestamp());
        }

        return true;
    }

    public function recentlyReauthenticated(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $at = (int) $request->session()->get(self::REAUTH, 0);

        return $at > 0 && now()->getTimestamp() - $at <= max(1, (int) config('legalworkspace.admin.reauth_minutes', 10)) * 60;
    }
}

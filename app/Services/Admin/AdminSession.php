<?php

namespace App\Services\Admin;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Services\Auth\UserSessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * The separate admin session (Phase 16, D3). A web cookie session only — never a mobile token.
 *
 *  - `start()`: the console is open (the flag), set right after the password at the admin sign-in. A pure Super Admin account
 *    (no advocate / client role) can only get a website session from the admin sign-in, so it needs no flag. Accounts that are
 *    also advocates or clients lose the flag after `legalworkspace.admin.session_idle_minutes` without admin activity; their
 *    ordinary session is not affected.
 * Sensitive actions also need the password again within `legalworkspace.admin.reauth_minutes`.
 */
class AdminSession
{
    private const FLAG = 'admin_session';

    private const REAUTH = 'admin_reauth_at';

    public function __construct(
        private readonly UserSessions $sessions,
        private readonly AdminAccess $access,
    ) {}

    /** Opens the console in this session after the password at the admin sign-in (also a fresh re-authentication). */
    public function start(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $now = now()->getTimestamp();
        $request->session()->put(self::FLAG, ['user' => $user->uuid, 'last' => $now]);
        $request->session()->put(self::REAUTH, $now);
        $this->sessions->markAdminStarted($request, $user);
    }

    public function end(Request $request): void
    {
        if ($request->hasSession()) {
            $this->sessions->markAdminEnded($request);
            $request->session()->forget([self::FLAG, self::REAUTH]);
        }
    }

    /** True when the console is open for the user in this session; refreshes the idle timer unless $touch is false. */
    public function valid(Request $request, User $user, bool $touch = true): bool
    {
        $idles = $this->needsFlag($user);
        if (! $idles) {
            return true; // a pure Super Admin: its website session comes only from the admin sign-in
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

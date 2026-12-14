<?php

namespace App\Support;

use App\Services\Platform\AppSettings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Configurable API rate limits (Phase 19, D5; docs/SYSTEM_OPERATIONS.md). Every named limiter that used a fixed number reads it
 * here from the app settings group `rate_limits` (defaults = the numbers used before Phase 19, some from `.env`), so nothing
 * changes until an admin edits a limit. A limiter may have companions: `ip` (a second bucket per network address) and hourly
 * limits. Setting keys are `rate_limits.<limiter with _>[_<variant>]_per_minute|_per_hour`.
 *
 * Refusals: the 429 renderer calls `recordRefusal()`, which finds the limiter that refused and adds one to an hourly cache counter
 * (no ids, no addresses); `refusals24h()` sums the last 24 hours for the console.
 */
final class RateLimits
{
    /**
     * Setting field => [default (int or config key), bounds [min, max], critical, limiter name].
     * Critical: sign-in, OTP, registration, password, admin and two-factor limits (re-authentication to change).
     */
    public const LIMITS = [
        'api_per_minute' => ['config:legalworkspace.api.rate_limit_per_minute', [10, 5000], false, 'api'],
        'auth_login_per_minute' => ['config:legalworkspace.auth.login_attempts_per_minute', [1, 100], true, 'auth-login'],
        'auth_login_ip_per_minute' => [30, [1, 500], true, 'auth-login'],
        'auth_admin_per_minute' => ['config:legalworkspace.auth.admin_login_attempts_per_minute', [1, 50], true, 'auth-admin'],
        'auth_admin_ip_per_hour' => [20, [1, 500], true, 'auth-admin'],
        'auth_otp_per_minute' => [5, [1, 50], true, 'auth-otp'],
        'auth_otp_ip_per_minute' => [20, [1, 500], true, 'auth-otp'],
        'auth_register_per_minute' => [10, [1, 200], true, 'auth-register'],
        'auth_password_per_minute' => [5, [1, 50], true, 'auth-password'],
        'admin_api_per_minute' => ['config:legalworkspace.admin.per_minute', [30, 5000], true, 'admin-api'],
        'admin_reauth_per_minute' => [5, [1, 50], true, 'admin-reauth'],
        'admin_reauth_per_hour' => [20, [1, 500], true, 'admin-reauth'],
        'admin_2fa_per_minute' => [5, [1, 50], true, 'admin-2fa'],
        'admin_2fa_per_hour' => [20, [1, 500], true, 'admin-2fa'],
        'account_sessions_per_minute' => [20, [1, 500], false, 'account-sessions'],
        'client_errors_per_minute' => [20, [1, 500], false, 'client-errors'],
        'billing_checkout_per_minute' => [10, [1, 200], false, 'billing-checkout'],
        'billing_export_per_minute' => [5, [1, 100], false, 'billing-export'],
        'billing_webhooks_per_minute' => [300, [10, 5000], false, 'billing-webhooks'],
        'documents_upload_per_minute' => [30, [1, 500], false, 'documents-upload'],
        'invitations_per_minute' => [20, [1, 500], false, 'invitations'],
        'push_tokens_per_minute' => [10, [1, 200], false, 'push-tokens'],
        'invitations_send_per_minute' => [10, [1, 200], false, 'invitations-send'],
        'chamber_invitations_per_minute' => [20, [1, 500], false, 'chamber-invitations'],
        'ai_chat_per_minute' => [10, [1, 200], false, 'ai-chat'],
        'ai_test_per_minute' => [10, [1, 100], false, 'ai-test'],
        'court_report_per_minute' => [20, [1, 500], false, 'court-report'],
        'court_directory_per_minute' => [10, [1, 200], false, 'court-directory'],
        'court_refresh_per_minute' => [10, [1, 200], false, 'court-refresh'],
        'court_test_per_minute' => [10, [1, 100], false, 'court-test'],
        'network_search_per_minute' => [60, [1, 1000], false, 'network-search'],
        'network_write_per_minute' => [20, [1, 500], false, 'network-write'],
        'finance_export_per_minute' => [10, [1, 200], false, 'finance-export'],
        'finance_remind_per_minute' => [20, [1, 500], false, 'finance-remind'],
        'chat_send_per_minute' => [60, [1, 1000], false, 'chat-send'],
        'chat_typing_per_minute' => [30, [1, 1000], false, 'chat-typing'],
        'chat_write_per_minute' => [60, [1, 1000], false, 'chat-write'],
        'community_write_per_minute' => [20, [1, 500], false, 'community-write'],
        'reports_per_minute' => [10, [1, 200], false, 'reports'],
        'email_verification_per_minute' => [5, [1, 50], false, 'email-verification'],
        'email_verify_per_minute' => [10, [1, 100], false, 'email-verify'],
        'search_per_minute' => ['config:legalworkspace.search.per_minute', [5, 1000], false, 'search'],
    ];

    private const REFUSALS_KEY = 'legalworkspace:rate-limit-refusals:';

    /** Requests a minute for $limiter (e.g. `auth-login`), or its variant (`ip`). */
    public static function perMinute(string $limiter, string $variant = ''): int
    {
        return self::value(self::field($limiter, $variant, 'per_minute'));
    }

    /** Requests an hour for the hourly companion of $limiter. */
    public static function perHour(string $limiter, string $variant = ''): int
    {
        return self::value(self::field($limiter, $variant, 'per_hour'));
    }

    public static function field(string $limiter, string $variant, string $unit): string
    {
        return str_replace('-', '_', $limiter).($variant !== '' ? '_'.$variant : '').'_'.$unit;
    }

    /** The default of a setting field (config read now, so `.env` and test overrides keep working). */
    public static function default(string $field): ?int
    {
        $default = self::LIMITS[$field][0] ?? null;
        if (is_string($default) && str_starts_with($default, 'config:')) {
            return (int) config(substr($default, 7));
        }

        return $default === null ? null : (int) $default;
    }

    /** @return array{0: int, 1: int} */
    public static function bounds(string $field): array
    {
        return self::LIMITS[$field][1];
    }

    private static function value(string $field): int
    {
        try {
            $value = app(AppSettings::class)->storedValue('rate_limits.'.$field);
        } catch (Throwable) {
            $value = null;
        }
        if (! is_numeric($value)) {
            return (int) self::default($field);
        }
        // A stored value was validated against the bounds; clamp again in case the bounds changed since.
        [$min, $max] = self::bounds($field);

        return max($min, min($max, (int) $value));
    }

    /** Called when a request is refused with 429: one more refusal for the limiter that refused it (cache only, no ids). */
    public static function recordRefusal(Request $request): void
    {
        try {
            $name = self::refusingLimiter($request);
            $bucket = self::REFUSALS_KEY.$name.':'.now()->utc()->format('YmdH');
            Cache::add($bucket, 0, now()->addHours(25));
            Cache::increment($bucket);
        } catch (Throwable) {
            // Counting refusals never changes the response.
        }
    }

    /** @return array<string, int> limiter => refusals in the last 24 hours */
    public static function refusals24h(): array
    {
        $names = array_values(array_unique(array_column(self::LIMITS, 3)));
        $names[] = 'other';
        $out = [];
        $now = now()->utc();
        foreach ($names as $name) {
            $keys = [];
            for ($h = 0; $h < 24; $h++) {
                $keys[] = self::REFUSALS_KEY.$name.':'.$now->copy()->subHours($h)->format('YmdH');
            }
            try {
                $out[$name] = (int) array_sum(array_map('intval', array_filter(Cache::many($keys), fn ($v) => $v !== null)));
            } catch (Throwable) {
                $out[$name] = 0;
            }
        }

        return $out;
    }

    /** The named limiter whose bucket is full for this request (route limiters first, then the global `api` limiter). */
    private static function refusingLimiter(Request $request): string
    {
        $names = [];
        foreach ((array) $request->route()?->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'throttle:')) {
                $names[] = explode(',', substr($middleware, 9))[0];
            }
        }
        $names[] = 'api';
        foreach (array_unique($names) as $name) {
            $limiter = RateLimiter::limiter($name);
            if ($limiter === null) {
                continue;
            }
            $limits = $limiter($request);
            foreach (is_array($limits) ? $limits : [$limits] as $limit) {
                if ($limit instanceof Limit && RateLimiter::tooManyAttempts(md5($name.$limit->key), $limit->maxAttempts)) {
                    return $name;
                }
            }
        }

        return 'other';
    }
}

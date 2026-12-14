<?php

namespace App\Services\Analytics;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records that a signed-in user was active today (per platform) and which product feature an API call used (Phase 17, D14).
 * Called by the TrackUsage middleware after the response; it only reads the already signed-in user, the route name and the
 * token / session kind, and only writes to the cache (UsageBuffer), so it adds no database query to any request.
 *
 * Platform rule (docs/BUSINESS_ANALYTICS.md): a cookie session of the website = `web`; a bearer token = the `X-Client-Platform`
 * header when it says android / ios, else the user agent (okhttp / Android → android; CFNetwork / Darwin / iPhone / iPad / iOS
 * → ios), else the token's device name, else `api`.
 */
final class UsageTracking
{
    public const PLATFORMS = ['web', 'android', 'ios', 'api'];

    public function __construct(private readonly UsageBuffer $buffer) {}

    public function track(Request $request, Response $response): void
    {
        if (! config('legalworkspace.analytics.tracking_enabled', true)) {
            return;
        }
        try {
            $guard = Auth::guard();
            if (! $guard->hasUser()) {
                return; // a guest request, or a route without authentication: nothing is resolved here
            }
            $user = $guard->user();
            if (! $user instanceof User || $response->getStatusCode() >= 500) {
                return;
            }
            $route = (string) ($request->route()?->getName() ?? '');
            if ($route === '' || str_starts_with($route, 'api.v1.admin.') || str_starts_with($route, 'api.v1.auth.')) {
                return; // console use and sign-in calls are not product usage
            }

            $date = self::today();
            $platform = self::platform($request, $user);
            if ($this->buffer->activityFlag($date, $platform, (int) $user->getKey())) {
                $this->buffer->push($date, ['t' => 'a', 'u' => (int) $user->getKey(), 'p' => $platform]);
            }

            if ($response->getStatusCode() < 400) {
                $feature = FeatureRouteMap::featureFor($route, $request);
                if ($feature !== null) {
                    $this->buffer->countEvent($date, $feature->value, (int) $user->getKey());
                }
            }
        } catch (Throwable $e) {
            report($e); // analytics never breaks a request
        }
    }

    public static function timezone(): string
    {
        return (string) config('legalworkspace.analytics.timezone', 'Asia/Kolkata');
    }

    public static function today(): string
    {
        return CarbonImmutable::now(self::timezone())->toDateString();
    }

    public static function platform(Request $request, User $user): string
    {
        $token = $user->currentAccessToken();
        if (! $token instanceof PersonalAccessToken) {
            return 'web';
        }
        $header = strtolower(trim((string) $request->headers->get('X-Client-Platform', '')));
        if (in_array($header, ['android', 'ios'], true)) {
            return $header;
        }

        return self::fromText((string) $request->userAgent()) ?? self::fromText((string) $token->name) ?? 'api';
    }

    private static function fromText(string $text): ?string
    {
        $text = strtolower($text);

        return match (true) {
            $text === '' => null,
            str_contains($text, 'okhttp'), str_contains($text, 'android') => 'android',
            str_contains($text, 'cfnetwork'), str_contains($text, 'darwin'), str_contains($text, 'iphone'),
            str_contains($text, 'ipad'), $text === 'ios', str_contains($text, ' ios') => 'ios',
            default => null,
        };
    }
}

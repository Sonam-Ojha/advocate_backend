<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the response language for API requests.
 *
 * Priority: `X-Locale` header → `Accept-Language` header → app default.
 * Only locales listed in config('legalworkspace.localization.supported_locales')
 * are accepted. The chosen locale is echoed back in `Content-Language`.
 *
 * The web and mobile clients send their UI language in `Accept-Language`;
 * after sign-in that language follows the user's saved preferred_locale.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $supported = array_keys(config('legalworkspace.localization.supported_locales', []));
        $locale = $this->resolve($request, $supported) ?? config('app.locale');

        app()->setLocale($locale);

        $response = $next($request);
        $response->headers->set('Content-Language', $locale);

        return $response;
    }

    /**
     * @param  array<int, string>  $supported
     */
    private function resolve(Request $request, array $supported): ?string
    {
        $explicit = $request->header('X-Locale');
        if (is_string($explicit)) {
            $code = strtolower(substr(trim($explicit), 0, 2));
            if (in_array($code, $supported, true)) {
                return $code;
            }
        }

        foreach ($request->getLanguages() as $language) {
            $code = strtolower(substr($language, 0, 2));
            if (in_array($code, $supported, true)) {
                return $code;
            }
        }

        return null;
    }
}

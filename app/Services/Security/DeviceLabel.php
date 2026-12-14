<?php

namespace App\Services\Security;

/**
 * A short, language-neutral device label from a user agent: "Chrome · Windows", "Safari · iOS", "App · Android"
 * (Phase 19, D3). Product and system names only; the raw user agent is never shown or stored by the sessions table.
 */
class DeviceLabel
{
    /** Browsers in matching order (Edge and Opera also say "Chrome"; Chrome also says "Safari"). */
    private const BROWSERS = [
        'Edge' => '/\bEdg(e|A|iOS)?\//',
        'Opera' => '/\b(OPR|Opera)\//',
        'Samsung Internet' => '/\bSamsungBrowser\//',
        'Firefox' => '/\b(Firefox|FxiOS)\//',
        'Chrome' => '/\b(Chrome|CriOS|Chromium)\//',
        'Safari' => '/\bVersion\/[\d.]+.*Safari\//',
    ];

    /** Apps and libraries the mobile app sends (Expo / React Native). */
    private const APPS = '/\b(okhttp|Expo|CFNetwork|Dalvik|ReactNative)\b/i';

    public static function fromUserAgent(?string $userAgent): string
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return 'Unknown device';
        }
        $system = self::system($ua);
        $client = self::browser($ua) ?? (preg_match(self::APPS, $ua) ? 'App' : null);
        $label = match (true) {
            $client !== null && $system !== null => "{$client} · {$system}",
            $client !== null => $client,
            $system !== null => $system,
            default => 'Unknown device',
        };

        return mb_substr($label, 0, 100);
    }

    private static function browser(string $ua): ?string
    {
        foreach (self::BROWSERS as $name => $pattern) {
            if (preg_match($pattern, $ua)) {
                return $name;
            }
        }

        return null;
    }

    private static function system(string $ua): ?string
    {
        return match (true) {
            (bool) preg_match('/\b(iPhone|iPad|iPod)\b|\biOS\b|CFNetwork/i', $ua) => 'iOS',
            (bool) preg_match('/\bAndroid\b|Dalvik|okhttp/i', $ua) => 'Android',
            (bool) preg_match('/\bCrOS\b/', $ua) => 'ChromeOS',
            (bool) preg_match('/\bWindows\b/', $ua) => 'Windows',
            (bool) preg_match('/\b(Macintosh|Mac OS X)\b/', $ua) => 'macOS',
            (bool) preg_match('/\bLinux\b/', $ua) => 'Linux',
            default => null,
        };
    }
}

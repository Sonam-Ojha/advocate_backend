<?php

namespace App\Support;

use App\Services\Features\FeatureGate;
use App\Services\Platform\AppSettings;

/**
 * Read-only view over config/legalworkspace.php.
 *
 * `publicPayload()` is the ONLY data exposed to unauthenticated clients via
 * GET /api/v1/config. It must never include credentials, provider keys or
 * internal hostnames.
 */
final class PlatformConfig
{
    /**
     * @return array<string, mixed>
     */
    public static function publicPayload(): array
    {
        $config = config('legalworkspace');

        $locales = [];
        foreach ($config['localization']['supported_locales'] as $code => $locale) {
            $locales[] = [
                'code' => $code,
                'native_name' => $locale['native_name'],
                'english_name' => $locale['english_name'],
                'dir' => $locale['dir'],
            ];
        }

        return [
            'branding' => [
                'app_name' => $config['branding']['app_name'],
                'company_name' => $config['branding']['company_name'],
                'support_email' => $config['branding']['support_email'],
                'website_url' => $config['branding']['website_url'],
                'logo_url' => $config['branding']['logo_url'],
            ],
            'localization' => [
                'default_locale' => $config['localization']['default_locale'],
                'fallback_locale' => $config['localization']['fallback_locale'],
                'supported_locales' => $locales,
            ],
            'auth' => [
                'email_password_enabled' => $config['auth']['email_password_enabled'],
                'mobile_otp_enabled' => $config['auth']['mobile_otp_enabled'],
                'advocate_self_registration' => $config['auth']['advocate_self_registration'],
                'advocate_verification_required' => $config['auth']['advocate_verification_required'],
                'otp_length' => $config['auth']['otp']['length'],
                'otp_resend_seconds' => $config['auth']['otp']['resend_cooldown_seconds'],
                // True while OTPs go to the development test adapter instead of SMS.
                'otp_test_mode' => $config['auth']['otp']['driver'] === 'log',
                'password_min_length' => 8,
            ],
            // Phase 16: the global switches (FeatureGate); a person's own state is auth/me `data.features`.
            'features' => app(FeatureGate::class)->globalStates(),
            // Phase 18: maintenance, app versions, registration switches and support details (database, cached; .env fallback).
            // Phase 19 (D6): `app.uploads` = the largest single upload per kind in MB (console setting, config default).
            'app' => [...app(AppSettings::class)->publicPayload(), 'uploads' => UploadLimits::all()],
            // Phase 18 (D8): coming-soon labels of features that are off or in beta, in both languages.
            'feature_labels' => [
                'en' => app(FeatureGate::class)->comingSoonLabels('en'),
                'hi' => app(FeatureGate::class)->comingSoonLabels('hi'),
            ],
            'documents' => [
                'max_upload_mb' => UploadLimits::mb('documents'),
                'max_files_per_upload' => $config['documents']['max_files_per_upload'],
                'scan_max_pages' => $config['documents']['scan_max_pages'],
                'scan_max_page_mb' => $config['documents']['scan_max_page_mb'],
                'allowed_extensions' => array_keys($config['documents']['types']),
                'ocr_enabled' => $config['documents']['ocr']['engine'] !== 'none',
                'ocr_languages' => explode('+', (string) $config['documents']['ocr']['languages']),
            ],
            'api' => [
                'version' => $config['api']['current_version'],
                'supported_versions' => $config['api']['supported_versions'],
            ],
        ];
    }
}

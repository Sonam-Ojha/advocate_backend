<?php

namespace Tests\Unit;

use App\Support\PlatformConfig;
use Illuminate\Support\Arr;
use Tests\TestCase;

class PlatformConfigTest extends TestCase
{
    public function test_public_payload_only_contains_whitelisted_sections(): void
    {
        $payload = PlatformConfig::publicPayload();

        $this->assertSame(['branding', 'localization', 'auth', 'features', 'app', 'feature_labels', 'documents', 'api'], array_keys($payload));
        $this->assertArrayNotHasKey('otp', $payload['auth']);
    }

    public function test_every_supported_locale_has_backend_translations(): void
    {
        foreach (array_keys(config('legalworkspace.localization.supported_locales')) as $locale) {
            foreach (['api.php', 'auth_api.php', 'notifications.php', 'practice.php', 'documents.php', 'hearings.php', 'tasks.php', 'notifications_api.php', 'chambers.php'] as $file) {
                $this->assertFileExists(lang_path("{$locale}/{$file}"), "lang/{$locale}/{$file} missing");
                $this->assertSame(
                    array_keys(Arr::dot(require lang_path("en/{$file}"))),
                    array_keys(Arr::dot(require lang_path("{$locale}/{$file}"))),
                    "lang/{$locale}/{$file} keys differ from English",
                );
            }
        }
    }

    public function test_public_payload_exposes_otp_test_mode_but_no_secrets(): void
    {
        config(['legalworkspace.auth.otp.driver' => 'log']);
        $auth = PlatformConfig::publicPayload()['auth'];

        $this->assertTrue($auth['otp_test_mode']);
        $this->assertSame(6, $auth['otp_length']);
        $this->assertArrayNotHasKey('token_ttl_minutes', $auth);
        $this->assertArrayNotHasKey('expose_test_code', $auth);
    }
}

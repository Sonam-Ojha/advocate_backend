<?php

namespace Tests\Feature\Phase19\Security;

use Illuminate\Support\Arr;
use Tests\TestCase;

/** Phase 19: lang/en and lang/hi `security.php` keep identical keys; the security notification kinds exist in both. */
class SecurityTranslationsTest extends TestCase
{
    public function test_security_translations_have_identical_keys(): void
    {
        $en = array_keys(Arr::dot(require lang_path('en/security.php')));
        $hi = array_keys(Arr::dot(require lang_path('hi/security.php')));
        sort($en);
        sort($hi);
        $this->assertSame($en, $hi);
    }

    public function test_security_notification_kinds_exist_in_both_languages(): void
    {
        foreach (['en', 'hi'] as $locale) {
            $notifications = require lang_path("{$locale}/notifications.php");
            foreach (['security_new_sign_in', 'security_failed_attempts', 'security_alert_admin'] as $kind) {
                $this->assertNotEmpty($notifications[$kind]['title'] ?? null, "{$locale}: {$kind}.title");
                $this->assertNotEmpty($notifications[$kind]['body'] ?? null, "{$locale}: {$kind}.body");
            }
            $this->assertStringContainsString(':device', $notifications['security_new_sign_in']['title']);
        }
    }
}

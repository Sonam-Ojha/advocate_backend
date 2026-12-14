<?php

namespace Tests\Feature\Phase19\System;

use Tests\TestCase;

/** Phase 19 group B2: `system.php` and the system notification kinds exist in English and Hindi with identical keys and placeholders. */
class SystemTranslationsTest extends TestCase
{
    /** @return array<string, list<string>> */
    private function shape(array $messages, string $prefix = ''): array
    {
        $shape = [];
        foreach ($messages as $key => $value) {
            if (is_array($value)) {
                $shape += $this->shape($value, $prefix.$key.'.');

                continue;
            }
            preg_match_all('/:[a-z_]+/', (string) $value, $matches);
            $placeholders = array_values(array_unique($matches[0]));
            sort($placeholders);
            $shape[$prefix.$key] = $placeholders;
        }
        ksort($shape);

        return $shape;
    }

    public function test_system_strings_and_notification_kinds_have_parity(): void
    {
        $this->assertSame($this->shape(require lang_path('en/system.php')), $this->shape(require lang_path('hi/system.php')));

        $en = require lang_path('en/notifications.php');
        $hi = require lang_path('hi/notifications.php');
        foreach (['system_health_alert', 'system_health_recovered', 'system_error_alert', 'system_backup_failed'] as $kind) {
            $this->assertArrayHasKey($kind, $en);
            $this->assertSame($this->shape($en[$kind]), $this->shape($hi[$kind]), $kind);
            $this->assertNotSame($en[$kind]['title'], $hi[$kind]['title']);
        }
        $this->assertSame('Backup failed', __('notifications.system_backup_failed.title', [], 'en'));
    }
}

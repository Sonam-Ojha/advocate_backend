<?php

namespace Tests\Feature\Billing\Phase17Payments;

use Illuminate\Support\Arr;
use Tests\TestCase;

/** Phase 17 group B: `payments_admin.php` en / hi parity; every refusal code used by the services and the new notification kinds. */
class PaymentTranslationsTest extends TestCase
{
    public function test_english_and_hindi_have_identical_keys(): void
    {
        $en = array_keys(Arr::dot(require lang_path('en/payments_admin.php')));
        $hi = array_keys(Arr::dot(require lang_path('hi/payments_admin.php')));
        sort($en);
        sort($hi);
        $this->assertSame($en, $hi);
    }

    public function test_every_refusal_code_in_the_payment_services_is_translated(): void
    {
        $codes = [];
        foreach (glob(app_path('{Services/Billing,Http/Controllers/Api/V1/Billing,Http/Controllers/Api/V1/Admin/Business}/*.php'), GLOB_BRACE) as $file) {
            preg_match_all("/payments_admin\.errors\.([a-z_]+)'/", (string) file_get_contents($file), $direct);
            preg_match_all("/->refuse\('([a-z_]+)'/", (string) file_get_contents($file), $refused);
            $codes = [...$codes, ...$direct[1], ...$refused[1]];
        }
        $codes = array_values(array_unique($codes));
        $this->assertNotEmpty($codes);
        foreach ($codes as $code) {
            foreach (['en', 'hi'] as $locale) {
                $this->assertNotSame("payments_admin.errors.{$code}", __("payments_admin.errors.{$code}", [], $locale), "{$code} ({$locale})");
            }
        }
    }

    public function test_new_notification_kinds_are_translated(): void
    {
        foreach (['expires_today', 'expired_reminder', 'refund_succeeded'] as $kind) {
            foreach (['en', 'hi'] as $locale) {
                foreach (['title', 'body'] as $part) {
                    $key = "notifications.subscription.{$kind}.{$part}";
                    $this->assertNotSame($key, __($key, [], $locale), "{$key} ({$locale})");
                }
            }
        }
    }
}

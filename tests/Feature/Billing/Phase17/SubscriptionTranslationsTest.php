<?php

namespace Tests\Feature\Billing\Phase17;

use App\Services\Billing\SubscriptionLifecycle;
use Illuminate\Support\Arr;
use ReflectionClass;
use Tests\TestCase;

/** Phase 17 group A: `subscriptions_admin.php` en / hi parity; every lifecycle reason and new notification kind translated. */
class SubscriptionTranslationsTest extends TestCase
{
    public function test_english_and_hindi_have_identical_keys(): void
    {
        $en = array_keys(Arr::dot(require lang_path('en/subscriptions_admin.php')));
        $hi = array_keys(Arr::dot(require lang_path('hi/subscriptions_admin.php')));
        sort($en);
        sort($hi);
        $this->assertSame($en, $hi);
    }

    public function test_every_reason_code_and_notification_kind_is_translated(): void
    {
        foreach ((new ReflectionClass(SubscriptionLifecycle::class))->getConstants() as $name => $value) {
            if (is_string($value)) {
                foreach (['en', 'hi'] as $locale) {
                    $this->assertNotSame("subscriptions_admin.reasons.{$value}", __("subscriptions_admin.reasons.{$value}", [], $locale), "{$name} ({$locale})");
                }
            }
        }
        foreach (['trial_extended', 'plan_invitation', 'cancel_requested', 'suspended', 'unsuspended', 'free_launch_ending', 'free_launch_ended'] as $kind) {
            foreach (['en', 'hi'] as $locale) {
                foreach (['title', 'body'] as $part) {
                    $key = "notifications.subscription.{$kind}.{$part}";
                    $this->assertNotSame($key, __($key, [], $locale), "{$key} ({$locale})");
                }
            }
        }
        // Hindi billing words: grace period is "रियायत अवधि", never "छूट".
        $this->assertStringContainsString('रियायत अवधि', __('subscriptions_admin.statuses.grace', [], 'hi'));
    }
}

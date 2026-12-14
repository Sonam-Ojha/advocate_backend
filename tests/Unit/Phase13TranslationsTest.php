<?php

namespace Tests\Unit;

use Tests\TestCase;

/** Phase 13: English and Hindi server messages keep identical keys and placeholders. */
class Phase13TranslationsTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $messages
     * @return array<string, array<int, string>> key → sorted placeholders
     */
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

    public function test_network_and_finance_messages_have_the_same_keys_and_placeholders_in_both_languages(): void
    {
        foreach (['network', 'finance'] as $file) {
            $english = $this->shape(require lang_path("en/{$file}.php"));
            $this->assertNotEmpty($english);
            $this->assertSame($english, $this->shape(require lang_path("hi/{$file}.php")), $file);
        }
        foreach (['network', 'fees'] as $group) {
            $this->assertSame(
                $this->shape((require lang_path('en/notifications.php'))[$group]),
                $this->shape((require lang_path('hi/notifications.php'))[$group]),
                $group,
            );
        }
        $this->assertNotSame(__('finance.payment_recorded', [], 'en'), __('finance.payment_recorded', [], 'hi'));
        $this->assertNotSame(__('network.referral_sent', [], 'en'), __('network.referral_sent', [], 'hi'));
        $this->assertNotSame(__('api.feature_disabled', [], 'en'), __('api.feature_disabled', [], 'hi'));
    }
}

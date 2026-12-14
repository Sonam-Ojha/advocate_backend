<?php

namespace Tests\Feature\Analytics;

use App\Enums\ExpenseCategory;
use App\Enums\UsageFeature;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** Phase 17 group D1: lang/en/analytics.php and lang/hi/analytics.php keep identical keys; every enum value has a label. */
class AnalyticsTranslationsTest extends TestCase
{
    public function test_english_and_hindi_have_the_same_keys(): void
    {
        $en = array_keys(Arr::dot(require lang_path('en/analytics.php')));
        $hi = array_keys(Arr::dot(require lang_path('hi/analytics.php')));
        sort($en);
        sort($hi);
        $this->assertSame($en, $hi);

        foreach (['en', 'hi'] as $locale) {
            foreach (ExpenseCategory::cases() as $c) {
                $this->assertNotSame("analytics.expense_categories.{$c->value}", __("analytics.expense_categories.{$c->value}", [], $locale));
            }
            foreach (UsageFeature::cases() as $f) {
                $this->assertNotSame("analytics.features.{$f->value}", __("analytics.features.{$f->value}", [], $locale));
            }
        }
        $this->assertNotSame(__('analytics.profit_disclaimer', [], 'en'), __('analytics.profit_disclaimer', [], 'hi'));
    }
}

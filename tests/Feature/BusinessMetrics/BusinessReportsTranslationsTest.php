<?php

namespace Tests\Feature\BusinessMetrics;

use App\Enums\ReportChannel;
use App\Enums\ReportFormat;
use App\Enums\ReportFrequency;
use App\Enums\ReportRunStatus;
use App\Enums\ReportType;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** Phase 17 group D2: lang/en|hi business_reports.php keep identical keys; every enum value and notification kind has text. */
class BusinessReportsTranslationsTest extends TestCase
{
    public function test_english_and_hindi_have_the_same_keys_and_every_value_has_a_label(): void
    {
        $en = array_keys(Arr::dot(require lang_path('en/business_reports.php')));
        $hi = array_keys(Arr::dot(require lang_path('hi/business_reports.php')));
        sort($en);
        sort($hi);
        $this->assertSame($en, $hi);

        $groups = [
            'types' => ReportType::cases(), 'frequencies' => ReportFrequency::cases(), 'formats' => ReportFormat::cases(),
            'channels' => ReportChannel::cases(), 'run_statuses' => ReportRunStatus::cases(),
        ];
        foreach (['en', 'hi'] as $locale) {
            foreach ($groups as $group => $cases) {
                foreach ($cases as $case) {
                    $key = "business_reports.{$group}.{$case->value}";
                    $this->assertNotSame($key, __($key, [], $locale));
                }
            }
            foreach (['title', 'body'] as $part) {
                $key = "notifications.business_reports.ready.{$part}";
                $this->assertNotSame($key, __($key, [], $locale));
            }
        }
        $this->assertNotSame(__('business_reports.types.revenue', [], 'en'), __('business_reports.types.revenue', [], 'hi'));
    }
}

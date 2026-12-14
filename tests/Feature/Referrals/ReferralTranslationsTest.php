<?php

namespace Tests\Feature\Referrals;

use App\Enums\PlatformReferralStatus;
use App\Enums\ReferralQualificationRule;
use App\Enums\ReferralRewardStatus;
use App\Enums\ReferralRewardType;
use App\Services\Referrals\ReferralRules;
use Illuminate\Support\Arr;
use Tests\TestCase;

/** Phase 17 group C: lang/en|hi/referrals.php keep identical keys; every enum value, reason code and notification kind has text. */
class ReferralTranslationsTest extends TestCase
{
    public function test_english_and_hindi_have_the_same_keys_and_every_label(): void
    {
        $en = array_keys(Arr::dot(require lang_path('en/referrals.php')));
        $hi = array_keys(Arr::dot(require lang_path('hi/referrals.php')));
        sort($en);
        sort($hi);
        $this->assertSame($en, $hi);

        foreach (['en', 'hi'] as $locale) {
            $keys = [
                ...array_map(fn ($c) => "referrals.statuses.{$c->value}", PlatformReferralStatus::cases()),
                ...array_map(fn ($c) => "referrals.reward_types.{$c->value}", ReferralRewardType::cases()),
                ...array_map(fn ($c) => "referrals.reward_statuses.{$c->value}", ReferralRewardStatus::cases()),
                ...array_map(fn ($c) => "referrals.qualification_rules.{$c->value}", ReferralQualificationRule::cases()),
                ...array_map(fn ($r) => "referrals.rejection_reasons.{$r}", ReferralRules::reasons()),
            ];
            foreach (ReferralRewardType::cases() as $type) {
                $keys[] = "notifications.referrals.reward_{$type->value}.title";
                $keys[] = "notifications.referrals.reward_{$type->value}.body";
            }
            foreach ($keys as $key) {
                $this->assertNotSame($key, __($key, [], $locale), "{$locale}: {$key}");
            }
        }
    }
}

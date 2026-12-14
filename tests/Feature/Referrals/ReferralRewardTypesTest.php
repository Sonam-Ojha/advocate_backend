<?php

namespace Tests\Feature\Referrals;

use App\Enums\CouponType;
use App\Enums\FeatureOverrideScope;
use App\Enums\PlatformReferralStatus;
use App\Enums\ReferralRewardStatus;
use App\Models\Coupon;
use App\Models\FeatureOverride;
use App\Models\ReferralReward;
use App\Models\User;
use App\Services\Ai\AiUsage;
use App\Services\Billing\CouponEngine;
use App\Services\Features\FeatureControl;
use App\Services\Features\FeatureGate;
use App\Services\Referrals\ReferralRewards;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (D13): each reward type is applied through its own module; pending rewards wait, retry and expire. */
class ReferralRewardTypesTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, ReferralTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: User} */
    private function qualifiedPair(array $settings): array
    {
        $this->enableProgram($settings);
        $referrer = $this->advocate();
        $referee = $this->makeActive($this->registerWith($this->codeOf($referrer)));
        $this->qualify();

        return [$referrer, $referee];
    }

    public function test_extra_days_wait_for_a_subscription_then_extend_it(): void
    {
        [$referrer, $referee] = $this->qualifiedPair(['referrer_reward_type' => 'extra_days', 'referrer_reward_value' => 15]);
        $reward = ReferralReward::query()->sole();
        $this->assertSame(ReferralRewardStatus::Pending, $reward->status);
        $this->assertSame('no_subscription', $reward->pending_reason);
        $this->assertSame(PlatformReferralStatus::Qualified, $this->referralOf($referee)->status);

        $this->trial($referrer, now()->addDays(3));
        $this->qualify();
        $reward->refresh();
        $this->assertSame(ReferralRewardStatus::Granted, $reward->status);
        $this->assertNull($reward->pending_reason);
        $this->assertSame('2026-12-30', $referrer->subscription()->first()->ends_at->toDateString());
        $this->assertSame(PlatformReferralStatus::Rewarded, $this->referralOf($referee)->status);
    }

    public function test_extra_ai_requests_for_the_current_month(): void
    {
        [$referrer] = $this->qualifiedPair(['referrer_reward_type' => 'extra_ai', 'referrer_reward_value' => 50]);
        $reward = ReferralReward::query()->sole();
        $this->assertSame(ReferralRewardStatus::Granted, $reward->status);
        $this->assertSame(50, app(AiUsage::class)->extra($referrer)['month']['requests']);
        $this->assertNotNull($reward->applied['adjustment'] ?? null);
    }

    public function test_feature_access_is_a_time_limited_user_override_that_never_replaces_an_admin_one(): void
    {
        $owner = $this->ownerAdmin();
        app(FeatureControl::class)->putOverride('community', FeatureOverrideScope::Role, 'advocate', false, 'Paused for advocates', null, $owner);
        [$referrer, $referee] = $this->qualifiedPair([
            'referrer_reward_type' => 'feature_access', 'referrer_reward_value' => 7,
            'referee_reward_type' => 'feature_access', 'referee_reward_value' => 7, 'reward_feature_key' => 'community',
        ]);
        $gate = app(FeatureGate::class);
        $this->assertTrue($gate->enabled('community', $referrer));
        $this->assertTrue($gate->enabled('community', $referee));
        $override = FeatureOverride::query()->where('target_user_id', $referrer->id)->sole();
        $this->assertNull($override->created_by);
        $this->assertSame('2026-12-19', $override->expires_at->toDateString());
        $this->assertTrue(app(FeatureControl::class)->isRewardOverride($override));

        Carbon::setTestNow('2026-12-20 10:00:00');
        app(FeatureGate::class)->flush();
        $this->assertFalse(app(FeatureGate::class)->enabled('community', $referrer));

        // An admin's own user override is never replaced: the reward waits (and later expires).
        $other = $this->advocate();
        app(FeatureControl::class)->putOverride('community', FeatureOverrideScope::User, $other, false, 'Restricted', null, $owner);
        $referee2 = $this->makeActive($this->registerWith($this->codeOf($other)));
        $this->qualify();
        $reward = ReferralReward::query()->where('user_id', $other->id)->sole();
        $this->assertSame(ReferralRewardStatus::Pending, $reward->status);
        $this->assertSame('feature_override_exists', $reward->pending_reason);
        $this->assertFalse(FeatureOverride::query()->where('target_user_id', $other->id)->sole()->enabled);
        $this->assertSame(ReferralRewardStatus::Granted, ReferralReward::query()->where('user_id', $referee2->id)->sole()->status);

        Carbon::setTestNow('2027-02-01 10:00:00');
        $this->qualify();
        $this->assertSame(ReferralRewardStatus::Expired, $reward->fresh()->status);
    }

    public function test_discount_coupon_is_a_single_use_coupon_for_the_beneficiary_only(): void
    {
        [$referrer] = $this->qualifiedPair(['referrer_reward_type' => 'discount_coupon', 'referrer_reward_value' => 20, 'coupon_discount_type' => 'percent']);
        $reward = ReferralReward::query()->sole();
        $this->assertSame(ReferralRewardStatus::Granted, $reward->status);
        $this->assertSame('percent', $reward->discount_type);
        $coupon = Coupon::query()->where('uuid', $reward->applied['coupon'])->sole();
        $this->assertSame($referrer->id, $coupon->user_id);
        $this->assertSame(CouponType::Percent, $coupon->type);
        $this->assertSame(20, $coupon->value);
        $this->assertSame(1, $coupon->max_redemptions);
        $this->assertSame('2027-01-11', $coupon->ends_at->toDateString());

        $plan = $this->billingPlan();
        $engine = app(CouponEngine::class);
        $this->assertNull($engine->evaluate($coupon, $referrer, $plan, 99900, 'INR')['refusal']);
        $this->assertSame(19980, $engine->evaluate($coupon, $referrer, $plan, 99900, 'INR')['discount_minor']);
        $this->assertSame('coupon_invalid', $engine->evaluate($coupon, $this->advocate(), $plan, 99900, 'INR')['refusal']);

        // The beneficiary sees the code in their rewards; revoking an unused coupon deactivates it.
        $this->withHeaders($this->bearer($referrer))->getJson('/api/v1/billing/referral/rewards')->assertOk()
            ->assertJsonPath('data.items.0.coupon_code', $coupon->code);
        // The admin list shows the reward but never the beneficiary's personal coupon code.
        $this->app['auth']->forgetGuards();
        $admin = $this->asAdmin($this->ownerAdmin())->getJson('/api/v1/admin/referrals')->assertOk();
        $this->assertSame('discount_coupon', $admin->json('data.items.0.rewards.0.type'));
        $this->assertStringNotContainsString($coupon->code, $admin->getContent());
        app(ReferralRewards::class)->revoke($reward, $this->ownerAdmin(), 'Duplicate account');
        $this->assertFalse($coupon->fresh()->is_active);
        $this->assertTrue($reward->fresh()->applied['reversed']);
    }

    public function test_advocate_only_rewards_are_not_created_for_a_client_beneficiary(): void
    {
        $this->enableProgram(['referrer_reward_type' => 'extra_ai', 'referrer_reward_value' => 10, 'eligible_referee_roles' => ['advocate']]);
        $client = $this->client();
        $referee = $this->makeActive($this->registerWith($this->codeOf($client)));
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Qualified, $this->referralOf($referee)->status);
        $this->assertSame(0, ReferralReward::query()->count());
    }
}

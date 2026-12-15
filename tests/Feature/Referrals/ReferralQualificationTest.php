<?php

namespace Tests\Feature\Referrals;

use App\Enums\PaymentStatus;
use App\Enums\PlatformReferralStatus;
use App\Enums\PlatformRole;
use App\Enums\ReferralQualificationRule;
use App\Enums\ReferralRewardStatus;
use App\Models\Payment;
use App\Models\PlatformReferral;
use App\Models\ReferralCampaign;
use App\Models\ReferralReward;
use App\Models\User;
use App\Services\Billing\Trials;
use App\Services\Referrals\PlatformReferrals;
use App\Services\Referrals\ReferralRewards;
use App\Services\Referrals\ReferralRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (D13): the hourly qualification command, abuse checks at qualification, limits and duplicate-reward prevention. */
class ReferralQualificationTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, ReferralTestHelpers, RefreshDatabase;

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

    /** @return array{0: User, 1: User} referrer (subscribed) and a registered referee */
    private function pair(?User $referrer = null): array
    {
        $referrer ??= $this->advocate();
        if ($referrer->subscription()->doesntExist()) {
            $this->subscribe($referrer, endsAt: now()->addDays(10));
        }

        return [$referrer, $this->registerWith($this->codeOf($referrer))];
    }

    public function test_the_rule_waits_for_a_verified_phone_and_cases_then_grants_once(): void
    {
        $this->enableProgram(['qualification_min_cases' => 2]);
        [$referrer, $referee] = $this->pair();

        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Registered, $this->referralOf($referee)->status);
        $this->assertNotNull($this->referralOf($referee)->last_checked_at);

        $this->makeActive($referee, cases: 1);
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Registered, $this->referralOf($referee)->status);

        $this->caseOf($referee);
        $this->qualify();
        $referral = $this->referralOf($referee);
        $this->assertSame(PlatformReferralStatus::Rewarded, $referral->status);
        $this->assertNotNull($referral->qualified_at);
        $this->assertNotNull($referral->rewarded_at);
        $this->assertNotNull($referral->referee_phone_hash);

        $reward = ReferralReward::query()->sole();
        $this->assertSame($referrer->id, $reward->user_id);
        $this->assertSame(ReferralRewardStatus::Granted, $reward->status);
        $this->assertSame('2027-01-21', $referrer->subscription()->first()->ends_at->toDateString()); // 10 + 30 days

        // Running again (or twice) changes nothing.
        $this->qualify();
        $this->qualify();
        $this->assertSame(1, ReferralReward::query()->count());
        $this->assertSame('2027-01-21', $referrer->subscription()->first()->ends_at->toDateString());
        $this->assertSame(1, $referrer->notifications()->get()->where('data.kind', 'referrals.reward_extra_days')->count());
    }

    public function test_concurrent_evaluation_and_the_unique_index_never_grant_twice(): void
    {
        $this->enableProgram(['referee_reward_type' => 'extra_ai', 'referee_reward_value' => 20]);
        [$referrer, $referee] = $this->pair();
        $this->makeActive($referee);
        $stale = $this->referralOf($referee);
        $copy = PlatformReferral::query()->find($stale->id);

        $service = app(ReferralRewards::class);
        $this->assertSame(ReferralRewards::QUALIFIED, $service->evaluate($stale));
        // A second worker holding the same (stale) referral re-reads it under the lock and does nothing.
        $this->assertSame(ReferralRewards::SKIPPED, $service->evaluate($copy));
        $this->assertSame(0, $service->retry($copy));
        $this->assertSame(2, ReferralReward::query()->count());
        $this->assertSame(1, DB::table('ai_usage_adjustments')->where('user_id', $referee->id)->count());

        $this->expectException(UniqueConstraintViolationException::class);
        $existing = ReferralReward::query()->where('user_id', $referrer->id)->sole();
        ReferralReward::query()->create([
            'platform_referral_id' => $existing->platform_referral_id, 'user_id' => $referrer->id, 'beneficiary' => 'referrer',
            'type' => 'extra_days', 'value' => 99, 'status' => 'pending',
        ]);
    }

    public function test_first_payment_rule(): void
    {
        $this->enableProgram(['qualification_rule' => ReferralQualificationRule::FirstPayment]);
        [, $referee] = $this->pair();
        $this->makeActive($referee, cases: 3);
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Registered, $this->referralOf($referee)->status);

        // A settlement of ₹0 (100 % coupon) is not a first payment.
        Payment::query()->create([
            'user_id' => $referee->id, 'gateway' => 'mock', 'gateway_order_id' => 'order_'.bin2hex(random_bytes(4)),
            'status' => PaymentStatus::Paid, 'amount_minor' => 0, 'currency' => 'INR', 'paid_at' => now(),
            ...$this->paymentExtras(),
        ]);
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Registered, $this->referralOf($referee)->status);

        Payment::query()->create([
            'user_id' => $referee->id, 'gateway' => 'mock', 'gateway_order_id' => 'order_'.bin2hex(random_bytes(4)),
            'status' => PaymentStatus::Paid, 'amount_minor' => 99900, 'currency' => 'INR', 'paid_at' => now(),
            ...$this->paymentExtras(),
        ]);
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Rewarded, $this->referralOf($referee)->status);
    }

    public function test_max_rewards_per_referrer(): void
    {
        $this->enableProgram(['max_rewards_per_referrer' => 2]);
        $referrer = $this->advocate();
        $referees = [];
        foreach (range(1, 3) as $_) {
            [, $referees[]] = $this->pair($referrer);
        }
        foreach ($referees as $r) {
            $this->makeActive($r);
        }
        $this->qualify();

        $statuses = collect($referees)->map(fn ($r) => $this->referralOf($r)->status->value)->all();
        $this->assertSame(['rewarded', 'rewarded', 'rejected'], $statuses);
        $this->assertSame(ReferralRules::REFERRER_LIMIT, $this->referralOf($referees[2])->rejection_reason);
        $this->assertSame(2, ReferralReward::query()->where('user_id', $referrer->id)->count());
    }

    public function test_campaign_limit_and_dates(): void
    {
        $this->enableProgram();
        $campaign = ReferralCampaign::query()->create(['name' => 'Launch', 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(5), 'max_rewarded_referrals' => 1]);
        [, $first] = $this->pair();
        [, $second] = $this->pair();
        $this->assertSame($campaign->id, $this->referralOf($first)->referral_campaign_id);
        $this->makeActive($first);
        $this->makeActive($second);

        // The campaign ending does not cancel referrals made during it.
        Carbon::setTestNow(now()->addDays(10));
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Rewarded, $this->referralOf($first)->status);
        $this->assertSame(ReferralRules::CAMPAIGN_LIMIT, $this->referralOf($second)->rejection_reason);
    }

    public function test_repeated_phone_numbers_and_ineligible_roles_are_rejected_with_a_reason(): void
    {
        $this->enableProgram();
        // A phone number that an older account used for its trial.
        [, $a] = $this->pair();
        $this->makeActive($a);
        $older = $this->advocate();
        DB::table('trial_claims')->insert(['user_id' => $older->id, 'phone_hash' => Trials::phoneHash($a->phone), 'claimed_at' => now()->subYear()]);

        // A phone number that already brought an earlier (rewarded) referral, moved to a new account later.
        [, $b] = $this->pair();
        $this->makeActive($b);
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Rewarded, $this->referralOf($b)->status);
        $oldPhone = $b->phone;
        $b->forceFill(['phone' => '+919000000009'])->save();
        [, $c] = $this->pair();
        $this->makeActive($c);
        $c->forceFill(['phone' => $oldPhone, 'phone_verified_at' => now()])->save();

        // Clients are not eligible referees by default.
        $this->enableProgram();
        $referrer = $this->advocate();
        // Clients register only from an invitation (no referral code on that form): attribute the code directly.
        $client = $this->makeUser(PlatformRole::Client, ['name' => 'Ravi']);
        app(PlatformReferrals::class)->attribute($client, $this->codeOf($referrer));
        $client->forceFill(['phone' => '+919000000002', 'phone_verified_at' => now()])->save();

        $this->qualify();
        $this->assertSame(ReferralRules::PHONE_USED_BEFORE, $this->referralOf($a)->rejection_reason);
        $this->assertSame(PlatformReferralStatus::Rewarded, $this->referralOf($b)->status);
        $this->assertSame(ReferralRules::PHONE_ALREADY_REFERRED, $this->referralOf($c)->rejection_reason);
        $this->assertSame(ReferralRules::ROLE_NOT_ELIGIBLE, $this->referralOf($client)->rejection_reason);
        $this->assertSame(0, ReferralReward::query()->whereIn('platform_referral_id', [$this->referralOf($a)->id, $this->referralOf($c)->id])->count());
    }

    public function test_the_command_does_nothing_while_the_program_is_off(): void
    {
        $this->enableProgram();
        [, $referee] = $this->pair();
        $this->makeActive($referee);
        $this->enableProgram(['enabled' => false]);
        $this->qualify();
        $this->assertSame(PlatformReferralStatus::Registered, $this->referralOf($referee)->status);
        $this->assertSame(0, ReferralReward::query()->count());
    }

    /** @return array<string, mixed> */
    private function paymentExtras(): array
    {
        return [
            'subscription_plan_id' => $this->billingPlan()->id, 'purpose' => 'new', 'base_minor' => 99900,
            'plan_snapshot' => ['name' => 'Professional', 'cycle' => 'monthly', 'months' => 1],
        ];
    }
}

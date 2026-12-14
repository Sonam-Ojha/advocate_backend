<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Models\TrialClaim;
use App\Services\Billing\Trials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D6: per-plan trials, one per account and per verified phone, admin extension, nothing charged afterwards. */
class TrialsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17BillingHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions(trialDays: 14);
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_plan_trial_uses_the_plan_length_once_per_account_and_phone(): void
    {
        $plan = $this->billingPlan(['code' => 'pro', 'trial_days' => 7, 'features' => ['ai_assistant']]);
        $noTrial = $this->billingPlan(['code' => 'no-trial', 'trial_eligible' => false]);
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/trial', ['plan' => $noTrial->uuid])->assertUnprocessable()
            ->assertJsonPath('code', 'plan_not_trial_eligible');
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/trial', ['plan' => $plan->uuid])->assertCreated()
            ->assertJsonPath('data.access.status', 'trial')->assertJsonPath('data.access.plan.code', 'pro')
            ->assertJsonPath('data.access.features', ['ai_assistant'])->assertJsonPath('data.access.days_left', 7);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/trial', ['plan' => $plan->uuid])->assertUnprocessable()
            ->assertJsonPath('code', 'trial_used');

        // The claim holds a hash of the verified phone, never the number.
        $claim = TrialClaim::query()->where('user_id', $advocate->id)->sole();
        $this->assertSame(Trials::phoneHash($advocate->phone), $claim->phone_hash);
        $this->assertStringNotContainsString(substr((string) preg_replace('/\D/', '', $advocate->phone), -10), json_encode($claim->getAttributes()));

        // The same verified number on another account (the first one changed theirs) gets no second trial.
        $phone = $advocate->phone;
        $advocate->forceFill(['phone' => '+919700000001'])->save();
        $second = $this->practiceOwner(['phone' => $phone, 'phone_verified_at' => now()]);
        $this->withHeaders($this->bearer($second))->postJson('/api/v1/billing/trial')->assertUnprocessable()
            ->assertJsonPath('code', 'trial_phone_used');
        $this->assertSame('trial_phone_used', app(Trials::class)->refusal($second));

        // An unverified number is not counted.
        $second->forceFill(['phone_verified_at' => null])->save();
        $this->assertNull(app(Trials::class)->refusal($second->fresh()));
    }

    public function test_the_automatic_trial_is_also_recorded_once(): void
    {
        $advocate = $this->practiceOwner();
        $this->assertSame('trial', $this->access($advocate)['status']);
        $this->assertSame(1, TrialClaim::query()->where('user_id', $advocate->id)->count());
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/trial')->assertUnprocessable()->assertJsonPath('code', 'trial_used');
    }

    public function test_admin_extends_a_trial_with_a_reason_and_nothing_is_charged_when_it_ends(): void
    {
        $advocate = $this->practiceOwner();
        $trial = $this->trial($advocate, Carbon::parse('2026-12-18 10:00', 'Asia/Kolkata'));
        $paidUser = $this->practiceOwner();
        $paid = $this->activatePlan($paidUser, $this->billingPlan());
        $admin = $this->adminWith(['subscriptions.view', 'subscriptions.edit']);

        // The trial ends: expired, no payment.
        $this->freezeNow('2026-12-19 10:00');
        $this->runTransitions();
        $this->assertSame(SubscriptionStatus::Expired, $trial->fresh()->status);
        $this->assertDatabaseCount('payments', 0);

        $this->asAdmin($admin);
        $this->postJson("/api/v1/admin/subscriptions/{$trial->uuid}/trial/extend", ['ends_at' => '2026-12-25'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/subscriptions/{$trial->uuid}/trial/extend", ['ends_at' => '2026-12-10', 'reason' => 'Bar exam'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/subscriptions/{$trial->uuid}/trial/extend", ['ends_at' => '2026-12-25', 'reason' => 'Hearing season'])->assertOk()
            ->assertJsonPath('data.subscription.status', 'trial')->assertJsonPath('data.access.status', 'trial')
            ->assertJsonPath('data.events.0.reason', 'trial_extended');
        $this->assertSame('2026-12-25', $trial->fresh()->ends_at->setTimezone('Asia/Kolkata')->format('Y-m-d'));
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $advocate->id, 'kind' => 'subscription.trial_extended']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'subscription.trial_extended', 'reason' => 'Hearing season']);

        // A paid period is never turned into a trial.
        $this->postJson("/api/v1/admin/subscriptions/{$paid->uuid}/trial/extend", ['ends_at' => '2027-12-25', 'reason' => 'Mistake'])->assertUnprocessable()
            ->assertJsonPath('code', 'not_a_trial');
        $this->assertSame(SubscriptionStatus::Active, Subscription::query()->find($paid->id)->status);
    }
}

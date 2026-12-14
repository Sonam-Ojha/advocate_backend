<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Models\AdminAuditLog;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use App\Services\Billing\SubscriptionLifecycle;
use App\Services\Billing\SubscriptionTransitionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D7: lifecycle statuses and transitions, cancel / undo, upgrade and downgrade, suspend, the hourly command. */
class SubscriptionLifecycleTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17BillingHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions(graceDays: 3);
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> */
    private function reasons(Subscription $subscription): array
    {
        return SubscriptionEvent::query()->where('subscription_id', $subscription->id)->orderBy('id')->pluck('reason')->all();
    }

    public function test_every_change_is_an_event_and_disallowed_transitions_are_refused(): void
    {
        $advocate = $this->practiceOwner();
        $subscription = $this->activatePlan($advocate, $this->billingPlan());
        $event = SubscriptionEvent::query()->where('subscription_id', $subscription->id)->sole();
        $this->assertSame([null, 'active', 'activated', 'system'], [$event->from_status, $event->to_status->value, $event->reason, $event->actor_type]);

        $this->assertTrue(SubscriptionLifecycle::allowed(SubscriptionStatus::Active, SubscriptionStatus::Grace));
        $this->assertFalse(SubscriptionLifecycle::allowed(SubscriptionStatus::Expired, SubscriptionStatus::Grace));
        $this->assertFalse(SubscriptionLifecycle::allowed(null, SubscriptionStatus::Expired));

        $subscription->forceFill(['status' => SubscriptionStatus::Expired])->save();
        try {
            app(SubscriptionLifecycle::class)->transition($subscription, SubscriptionStatus::Grace, SubscriptionLifecycle::PERIOD_ENDED);
            $this->fail('expired → grace must be refused');
        } catch (SubscriptionTransitionException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
            $this->assertSame('transition_not_allowed', $e->getResponse()->getData(true)['code']);
        }
        $this->assertSame(1, SubscriptionEvent::query()->where('subscription_id', $subscription->id)->count());
    }

    public function test_cancel_keeps_access_until_the_period_end_then_the_subscription_is_cancelled(): void
    {
        $advocate = $this->practiceOwner();
        $subscription = $this->activatePlan($advocate, $this->billingPlan(), Carbon::parse('2026-12-20 18:00', 'Asia/Kolkata'));
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/billing/cancel')->assertOk()
            ->assertJsonPath('data.access.status', 'active')->assertJsonPath('data.access.cancel_at_period_end', true);
        $this->withHeaders($headers)->postJson('/api/v1/billing/cancel')->assertUnprocessable()->assertJsonPath('code', 'cannot_cancel');
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $advocate->id, 'kind' => 'subscription.cancel_requested']);

        $this->withHeaders($headers)->deleteJson('/api/v1/billing/cancel')->assertOk()->assertJsonPath('data.access.cancel_at_period_end', false);
        $this->withHeaders($headers)->deleteJson('/api/v1/billing/cancel')->assertUnprocessable()->assertJsonPath('code', 'not_cancelled');
        $this->withHeaders($headers)->postJson('/api/v1/billing/cancel')->assertOk();

        // After the end: cancelled at once (no grace), read-only while enforcement is on.
        $this->freezeNow('2026-12-20 19:00');
        $this->assertSame('cancelled', $this->access($advocate)['status']);
        $this->artisan('legalworkspace:subscription-transitions')->assertSuccessful();
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->fresh()->status);
        $this->assertSame('read_only', $this->access($advocate)['mode']);
        $this->assertSame(['activated', 'cancel_requested', 'cancel_undone', 'cancel_requested', 'cancelled_at_period_end'], $this->reasons($subscription));

        // The history endpoint returns codes only.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/subscription/history')->assertOk()
            ->assertJsonPath('data.items.0.reason', 'cancelled_at_period_end')->assertJsonPath('data.items.0.to_status', 'cancelled');

        // Buying again reactivates it.
        $this->activatePlan($advocate, $this->billingPlan());
        $this->assertSame('active', $this->access($advocate)['status']);
    }

    public function test_downgrade_is_scheduled_for_the_period_end_and_upgrade_previews_a_proration_credit(): void
    {
        $this->billingSettings(['proration_policy' => 'credit_unused']);
        $basic = $this->billingPlan(['code' => 'basic', 'price_minor' => 30000, 'features' => ['ai_assistant']]);
        $pro = $this->billingPlan(['code' => 'pro', 'price_minor' => 90000]);
        $advocate = $this->practiceOwner();
        $subscription = $this->activatePlan($advocate, $pro);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/billing/plan-change/preview', ['plan' => $pro->uuid])->assertOk()
            ->assertJsonPath('data.kind', 'renewal');
        $this->withHeaders($headers)->postJson('/api/v1/billing/plan-change/preview', ['plan' => $basic->uuid])->assertOk()
            ->assertJsonPath('data.kind', 'downgrade')->assertJsonPath('data.effective', 'period_end')
            ->assertJsonPath('data.credit_minor', 0);
        $this->withHeaders($headers)->postJson('/api/v1/billing/plan-change', ['plan' => $basic->uuid])->assertOk()
            ->assertJsonPath('data.access.scheduled_change.plan.code', 'basic')
            ->assertJsonPath('data.access.plan.code', 'pro');
        $this->withHeaders($headers)->postJson('/api/v1/billing/plan-change', ['plan' => $pro->uuid])->assertUnprocessable()
            ->assertJsonPath('code', 'change_renewal');
        $this->withHeaders($headers)->deleteJson('/api/v1/billing/plan-change')->assertOk()->assertJsonPath('data.access.scheduled_change', null);
        $this->withHeaders($headers)->deleteJson('/api/v1/billing/plan-change')->assertUnprocessable()->assertJsonPath('code', 'no_scheduled_change');
        $this->withHeaders($headers)->postJson('/api/v1/billing/plan-change', ['plan' => $basic->uuid])->assertOk();

        // At the period end the scheduled plan becomes the plan to renew; nothing is charged; the usual grace follows.
        $this->freezeNow($subscription->ends_at->copy()->addHour()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'));
        $done = $this->runTransitions();
        $this->assertSame(1, $done['changed']);
        $row = $subscription->fresh();
        $this->assertSame(SubscriptionStatus::Grace, $row->status);
        $this->assertSame($basic->id, $row->subscription_plan_id);
        $this->assertNull($row->scheduled_plan_version_id);
        $this->assertDatabaseCount('payments', 0);

        // Upgrade preview from a basic paid period (bought with a payment) half used: a credit for the unused part.
        $other = $this->practiceOwner();
        $this->freezeNow('2027-03-01 00:00');
        $running = $this->activatePlan($other, $basic->fresh(), now()->addDays(30));
        // The credit comes from what was paid for the period, never from the list price alone.
        $settled = fn (User $user, int $amount, int $tax = 0) => Payment::query()->create([
            'user_id' => $user->id, 'gateway' => 'mock', 'gateway_order_id' => 'order_'.bin2hex(random_bytes(4)),
            'subscription_plan_id' => $basic->id, 'plan_version_id' => $running->fresh()->plan_version_id, 'purpose' => 'new',
            'status' => PaymentStatus::Paid, 'base_minor' => 30000, 'tax_minor' => $tax, 'amount_minor' => $amount, 'currency' => 'INR',
            'paid_at' => now(), 'plan_snapshot' => ['name' => 'Basic', 'cycle' => 'monthly', 'months' => 1],
        ]);
        $settled($other, 35400, 5400);
        $this->freezeNow('2027-03-16 00:00');
        $preview = $this->withHeaders($this->bearer($other))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $pro->uuid])->assertOk()
            ->assertJsonPath('data.kind', 'upgrade')->assertJsonPath('data.effective', 'immediate')->json('data');
        $this->assertSame(15000, $preview['credit_minor']);
        $this->assertSame(90000 - 15000, $preview['quote']['payable_minor']);

        // A period settled with a 100 % coupon (Rs 0) gives no credit; a half-price coupon gives half.
        $this->freezeNow('2027-03-01 00:00');
        $coupon = $this->practiceOwner();
        $this->activatePlan($coupon, $basic->fresh(), now()->addDays(30));
        $settled($coupon, 0);
        $half = $this->practiceOwner();
        $this->activatePlan($half, $basic->fresh(), now()->addDays(30));
        $settled($half, 15000);
        $this->freezeNow('2027-03-16 00:00');
        $this->app['auth']->forgetGuards();
        $this->assertSame(0, $this->withHeaders($this->bearer($coupon))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $pro->uuid])->json('data.credit_minor'));
        $this->app['auth']->forgetGuards();
        $this->assertSame(7500, $this->withHeaders($this->bearer($half))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $pro->uuid])->json('data.credit_minor'));
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($other))->postJson('/api/v1/billing/plan-change', ['plan' => $pro->uuid])->assertUnprocessable()
            ->assertJsonPath('code', 'change_upgrade');

        // With the default policy (none) there is no credit.
        $this->billingSettings(['proration_policy' => 'none']);
        $this->assertSame(0, $this->withHeaders($this->bearer($other))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $pro->uuid])->json('data.credit_minor'));
        $this->assertSame(SubscriptionSource::Payment, $running->fresh()->source);
    }

    public function test_free_plan_starts_without_a_payment_and_a_scheduled_free_downgrade_starts_at_the_period_end(): void
    {
        $free = $this->billingPlan(['code' => 'free', 'price_minor' => 0, 'features' => [], 'limits' => ['active_cases' => 5]]);
        $paid = $this->billingPlan(['code' => 'paid']);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/billing/free-plan', ['plan' => $paid->uuid])->assertUnprocessable()->assertJsonPath('code', 'plan_not_free');
        $this->withHeaders($headers)->postJson('/api/v1/billing/free-plan', ['plan' => $free->uuid])->assertOk()
            ->assertJsonPath('data.access.status', 'active')->assertJsonPath('data.access.plan.code', 'free')
            ->assertJsonPath('data.access.limits.active_cases', 5)->assertJsonPath('data.subscription.source', 'free');
        $this->assertDatabaseCount('payments', 0);

        // A paid advocate choosing the free plan: scheduled, then started where the paid period ended.
        $other = $this->practiceOwner();
        $subscription = $this->activatePlan($other, $paid);
        $this->withHeaders($this->bearer($other))->postJson('/api/v1/billing/free-plan', ['plan' => $free->uuid])->assertOk()
            ->assertJsonPath('data.access.scheduled_change.plan.code', 'free');
        $this->freezeNow($subscription->ends_at->copy()->addHour()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'));
        $this->runTransitions();
        $row = $subscription->fresh();
        $this->assertSame(SubscriptionStatus::Active, $row->status);
        $this->assertSame(SubscriptionSource::Free, $row->source);
        $this->assertSame($free->id, $row->subscription_plan_id);
    }

    public function test_periods_move_to_grace_then_expired_and_the_command_is_idempotent(): void
    {
        $advocate = $this->practiceOwner();
        $subscription = $this->activatePlan($advocate, $this->billingPlan(['grace_days' => 2]), Carbon::parse('2026-12-20 18:00', 'Asia/Kolkata'));
        $trialUser = $this->practiceOwner();
        $trial = $this->trial($trialUser, Carbon::parse('2026-12-18 10:00', 'Asia/Kolkata'));

        $this->freezeNow('2026-12-21 09:00');
        $this->assertSame(['cancelled' => 0, 'changed' => 0, 'grace' => 1, 'expired' => 1, 'notices' => 0, 'paid_mode_started' => false], $this->runTransitions());
        $this->assertSame(SubscriptionStatus::Grace, $subscription->fresh()->status);
        $this->assertSame(SubscriptionStatus::Expired, $trial->fresh()->status);
        $this->assertSame(0, array_sum(array_filter($this->runTransitions(), 'is_int')));

        // The plan's own grace days (2) decide the end of grace.
        $this->freezeNow('2026-12-22 19:00');
        $this->runTransitions();
        $this->assertSame(SubscriptionStatus::Expired, $subscription->fresh()->status);
        $this->assertSame(['activated', 'period_ended', 'grace_ended'], $this->reasons($subscription));
    }

    public function test_admin_suspends_and_unsuspends_with_reauth_and_lists_subscriptions(): void
    {
        $advocate = $this->practiceOwner(['name' => 'Asha Verma']);
        $subscription = $this->activatePlan($advocate, $this->billingPlan(['code' => 'pro']), now()->addDays(10));
        // A fixed name and email: a generated one ("Natasha", "prashant@…") can also match the search for "Asha".
        $trialUser = $this->practiceOwner(['name' => 'Ravi Kumar', 'email' => 'ravi.trial@example.test']);
        $this->trial($trialUser, now()->addDays(5));
        $admin = $this->adminWith(['subscriptions.view', 'subscriptions.edit']);

        $this->asAdmin($admin);
        $listed = $this->getJson('/api/v1/admin/subscriptions?status=active')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.user.uuid', $advocate->uuid)->json('data.items.0.user');
        // Lists mask contacts; the detail page shows them in full (KNOWN_ISSUES #185).
        $this->assertNotSame($advocate->email, $listed['email']);
        $this->assertStringContainsString('@', (string) $listed['email']);
        $this->assertNotSame($advocate->phone, $listed['phone']);
        $this->getJson("/api/v1/admin/subscriptions/{$subscription->uuid}")->assertOk()->assertJsonPath('data.user.email', $advocate->email);
        $this->getJson('/api/v1/admin/subscriptions?search=Asha')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/admin/subscriptions/trials')->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/admin/subscriptions/expiring?days=7')->assertOk()->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.status', 'trial');
        $this->getJson('/api/v1/admin/subscriptions/expiring?days=30')->assertOk()->assertJsonCount(2, 'data.items');
        $detail = $this->getJson("/api/v1/admin/subscriptions/{$subscription->uuid}")->assertOk()
            ->assertJsonPath('data.events.0.reason', 'activated')->json('data');
        $this->assertArrayNotHasKey('id', $detail['subscription']);

        $this->asAdmin($admin, reauth: false);
        $this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/suspend", ['reason' => 'Chargeback'])->assertForbidden()
            ->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin);
        $this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/suspend", ['reason' => 'Chargeback review'])->assertOk()
            ->assertJsonPath('data.subscription.status', 'suspended')->assertJsonPath('data.access.status', 'suspended')
            ->assertJsonPath('data.access.mode', 'read_only');
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $advocate->id, 'kind' => 'subscription.suspended']);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'subscription.suspended')->where('reason', 'Chargeback review')->exists());

        // A suspended advocate cannot write and cannot be activated by a payment.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', ['type' => 'individual', 'preferred_locale' => 'en', 'name' => 'X', 'phone' => '+919811111111'])->assertStatus(402);
        try {
            $this->activatePlan($advocate, $this->billingPlan());
            $this->fail('a suspended subscription must not be activated');
        } catch (SubscriptionTransitionException $e) {
            $this->assertSame('subscription_suspended', $e->getResponse()->getData(true)['code']);
        }

        // Unsuspending needs re-authentication too (audit 2026-12-13).
        $this->asAdmin($admin, reauth: false);
        $this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/unsuspend", ['reason' => 'Resolved'])->assertForbidden()
            ->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin);
        $this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/unsuspend", ['reason' => 'Resolved'])->assertOk()
            ->assertJsonPath('data.subscription.status', 'active');
        $this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/unsuspend", ['reason' => 'Again'])->assertUnprocessable()
            ->assertJsonPath('code', 'not_suspended');
        $this->assertSame(['activated', 'suspended', 'unsuspended'], $this->reasons($subscription));

        // View-only admins cannot change anything.
        $this->asAdmin($this->adminWith(['subscriptions.view']));
        $this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/unsuspend", ['reason' => 'x'])->assertForbidden();
    }

    public function test_an_admin_never_grants_benefits_to_their_own_account(): void
    {
        // An advocate invited to the console with every billing, AI, feature and coupon permission.
        $self = $this->practiceOwner();
        $subscription = $this->activatePlan($self, $this->billingPlan(['code' => 'self']), now()->addDays(10));
        $this->adminWith(['billing.view', 'billing.edit', 'complimentary.view', 'complimentary.create', 'complimentary.edit',
            'subscriptions.view', 'subscriptions.edit', 'ai.view', 'ai.edit', 'features.view', 'features.edit', 'coupons.view', 'coupons.edit'], $self);
        $this->asAdmin($self);
        $mine = $self->uuid;
        $refused = fn ($response) => $response->assertForbidden()->assertJsonPath('code', 'not_yourself');

        $refused($this->postJson("/api/v1/admin/billing/subscribers/{$mine}/complimentary", ['type' => 'lifetime', 'reason' => 'For me']));
        $refused($this->postJson("/api/v1/admin/billing/subscribers/{$mine}/subscription/extend", ['ends_at' => now()->addYear()->toDateString(), 'reason' => 'For me']));
        $refused($this->postJson("/api/v1/admin/subscriptions/{$subscription->uuid}/suspend", ['reason' => 'Myself']));
        $refused($this->postJson("/api/v1/admin/ai/users/{$mine}/adjustments", ['period' => 'month', 'extra_requests' => 1000, 'reason' => 'For me']));
        $refused($this->postJson('/api/v1/admin/features/ai_assistant/overrides', ['scope' => 'user', 'target' => $mine, 'enabled' => true, 'reason' => 'For me']));
        $refused($this->postJson('/api/v1/admin/coupons', ['code' => 'MINEONLY', 'name' => 'Mine', 'type' => 'percent', 'value' => 100, 'user' => $mine, 'reason' => 'For me']));
        $this->assertDatabaseCount('complimentary_accesses', 0);

        // The same admin can still act for someone else.
        $other = $this->practiceOwner();
        $this->postJson("/api/v1/admin/billing/subscribers/{$other->uuid}/complimentary", ['type' => 'lifetime', 'reason' => 'Partner programme'])
            ->assertCreated();
    }
}

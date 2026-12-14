<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\PlanStatus;
use App\Models\AdminAuditLog;
use App\Models\BillingAudit;
use App\Models\PlanInvitation;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D1, D2: the Super Admin plan builder — versions, duplicate, status, archive, invitations, visibility. */
class PlanBuilderTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17BillingHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function planInput(array $overrides = []): array
    {
        return [
            'code' => 'pro-monthly', 'name' => 'Professional', 'name_hi' => 'प्रोफ़ेशनल',
            'billing_cycle' => 'monthly', 'price_minor' => 99900, 'discount_percent' => 10, 'discount_minor' => 5000,
            'features' => ['ai_assistant', 'chambers'], 'limits' => ['active_cases' => 50, 'storage_mb' => 1024],
            'visibility' => 'public', 'is_recommended' => true, 'promo_label' => 'Launch offer',
            'trial_eligible' => true, 'trial_days' => 7, 'grace_days' => 5,
            ...$overrides,
        ];
    }

    public function test_plan_is_created_as_a_draft_with_a_first_version_and_a_quote(): void
    {
        $this->asAdmin($this->adminWith(['plans.view', 'plans.edit']));

        $response = $this->postJson('/api/v1/admin/plans', $this->planInput())->assertCreated()
            ->assertJsonPath('data.plan.status', 'draft')
            ->assertJsonPath('data.plan.is_active', false)
            ->assertJsonPath('data.plan.is_recommended', true)
            ->assertJsonPath('data.plan.trial_days', 7)
            ->assertJsonPath('data.current_version.version', 1)
            // 999.00 − 10 % (99.90) − 50.00 fixed = 849.10
            ->assertJsonPath('data.quote.base_minor', 99900)
            ->assertJsonPath('data.quote.discount_minor', 14990)
            ->assertJsonPath('data.quote.net_minor', 84910);
        $this->assertArrayNotHasKey('id', $response->json('data.plan'));
        $this->assertSame(1, SubscriptionPlanVersion::query()->count());
        $this->assertTrue(AdminAuditLog::query()->where('action', 'plan.created')->exists());

        // A days-based plan (custom cycle).
        $this->postJson('/api/v1/admin/plans', $this->planInput(['code' => 'court-week', 'duration_unit' => 'days', 'duration_days' => 10, 'price_minor' => 0, 'discount_minor' => 0]))
            ->assertCreated()->assertJsonPath('data.plan.billing_cycle', 'custom')
            ->assertJsonPath('data.plan.duration_days', 10)->assertJsonPath('data.plan.is_free', true);

        // Unknown limit keys, a fixed discount above the price and a taken code are refused.
        $this->postJson('/api/v1/admin/plans', $this->planInput(['code' => 'x1', 'limits' => ['nope' => 1]]))->assertUnprocessable();
        $this->postJson('/api/v1/admin/plans', $this->planInput(['code' => 'x2', 'price_minor' => 100, 'discount_minor' => 500]))->assertUnprocessable();
        $this->postJson('/api/v1/admin/plans', $this->planInput())->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_editing_terms_creates_a_new_version_only_when_subscribers_hold_the_current_one(): void
    {
        $admin = $this->adminWith(['plans.view', 'plans.edit']);
        $plan = $this->billingPlan(['price_minor' => 50000, 'limits' => ['active_cases' => 10]]);
        $this->asAdmin($admin);

        // No subscribers: the edit updates version 1 in place.
        $this->patchJson("/api/v1/admin/plans/{$plan->uuid}", ['price_minor' => 60000])->assertOk()
            ->assertJsonPath('data.current_version.version', 1)->assertJsonPath('data.current_version.price_minor', 60000);

        // A subscriber pinned to version 1 keeps it; the next edit makes version 2.
        $advocate = $this->practiceOwner();
        $subscription = $this->activatePlan($advocate, $plan->fresh());
        $v1 = $subscription->plan_version_id;
        $this->asAdmin($admin);
        $this->patchJson("/api/v1/admin/plans/{$plan->uuid}", ['price_minor' => 70000, 'limits' => ['active_cases' => 20]])->assertOk()
            ->assertJsonPath('data.current_version.version', 2)
            ->assertJsonPath('data.versions.0.version', 2)->assertJsonPath('data.versions.0.subscribers', 0)
            ->assertJsonPath('data.versions.1.version', 1)->assertJsonPath('data.versions.1.subscribers', 1);

        $this->assertSame($v1, $subscription->fresh()->plan_version_id);
        $this->assertSame(10, $subscription->fresh()->terms()->limitValues()['active_cases']);
        // A name-only change makes no new version.
        $this->patchJson("/api/v1/admin/plans/{$plan->uuid}", ['name' => 'Pro'])->assertOk()->assertJsonPath('data.current_version.version', 2);
        $this->getJson("/api/v1/admin/plans/{$plan->uuid}/versions")->assertOk()->assertJsonCount(2, 'data.items');
        $this->assertSame(2, $plan->fresh()->currentVersion()->version);
    }

    public function test_duplicate_status_and_archive(): void
    {
        $admin = $this->adminWith(['plans.view', 'plans.edit']);
        $plan = $this->billingPlan();
        $this->asAdmin($admin);

        $copy = $this->postJson("/api/v1/admin/plans/{$plan->uuid}/duplicate", ['code' => 'pro-copy'])->assertCreated()
            ->assertJsonPath('data.plan.status', 'draft')->assertJsonPath('data.plan.code', 'pro-copy')->json('data.plan.uuid');
        $this->assertSame($plan->features, SubscriptionPlan::query()->where('uuid', $copy)->first()->features);

        $this->postJson("/api/v1/admin/plans/{$copy}/status", ['status' => 'active'])->assertOk()->assertJsonPath('data.plan.status', 'active')
            ->assertJsonPath('data.plan.is_active', true);
        $this->postJson("/api/v1/admin/plans/{$copy}/status", ['status' => 'archived'])->assertUnprocessable();

        // Archive needs re-authentication and a reason.
        $this->asAdmin($admin, reauth: false);
        $this->postJson("/api/v1/admin/plans/{$copy}/archive", ['reason' => 'Replaced'])->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin);
        $this->postJson("/api/v1/admin/plans/{$copy}/archive", [])->assertUnprocessable();
        $this->postJson("/api/v1/admin/plans/{$copy}/archive", ['reason' => 'Replaced by a new plan'])->assertOk()
            ->assertJsonPath('data.plan.status', 'archived')->assertJsonPath('data.plan.is_active', false);
        $this->assertSame(PlanStatus::Archived, SubscriptionPlan::query()->where('uuid', $copy)->first()->status);
        $this->patchJson("/api/v1/admin/plans/{$copy}", ['name' => 'Again'])->assertUnprocessable();
        $this->postJson("/api/v1/admin/plans/{$copy}/status", ['status' => 'active'])->assertUnprocessable()->assertJsonPath('code', 'plan_archived');
        $this->assertTrue(BillingAudit::query()->where('type', 'plan_archived')->exists());
        $this->assertTrue(AdminAuditLog::query()->where('action', 'plan.archived')->where('reason', 'Replaced by a new plan')->exists());

        // Filter by status.
        $this->getJson('/api/v1/admin/plans?status=archived')->assertOk()->assertJsonCount(1, 'data.plans');
    }

    public function test_permissions_view_only_admin_cannot_edit_and_tokens_are_refused(): void
    {
        $plan = $this->billingPlan();
        $this->asAdmin($this->adminWith(['plans.view']));
        $this->getJson('/api/v1/admin/plans')->assertOk();
        $this->postJson('/api/v1/admin/plans', $this->planInput())->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->patchJson("/api/v1/admin/plans/{$plan->uuid}", ['name' => 'X'])->assertForbidden();

        $this->asAdmin($this->adminWith(['subscriptions.view']));
        $this->getJson('/api/v1/admin/plans')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/admin/plans')->assertForbidden();
    }

    public function test_visibility_invitations_and_promotion_window_decide_what_an_advocate_sees(): void
    {
        $public = $this->billingPlan(['code' => 'public-plan']);
        $invitation = $this->billingPlan(['code' => 'invite-plan', 'visibility' => 'invitation']);
        $this->billingPlan(['code' => 'hidden-plan', 'visibility' => 'hidden']);
        $this->billingPlan(['code' => 'draft-plan', 'status' => 'draft']);
        $this->billingPlan(['code' => 'later-plan', 'available_from' => now()->addDays(5)]);
        $this->billingPlan(['code' => 'ended-plan', 'available_until' => now()->subDay()]);
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();

        $codes = fn ($user) => collect($this->withHeaders($this->bearer($user))->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonPath('data.plans_visible', true)->json('data.plans'))->pluck('code')->all();
        $this->assertSame(['public-plan'], $codes($advocate));

        $admin = $this->adminWith(['plans.view', 'plans.edit']);
        $this->asAdmin($admin);
        $invite = $this->postJson("/api/v1/admin/plans/{$invitation->uuid}/invitations", ['user' => $advocate->uuid, 'expires_at' => '2027-01-31'])
            ->assertCreated()->assertJsonPath('data.valid', true)->json('data.uuid');
        $this->assertSame(['public-plan', 'invite-plan'], $codes($advocate));
        $this->assertSame(['public-plan'], $codes($other));
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/plan-invitations')->assertOk()
            ->assertJsonPath('data.items.0.plan.code', 'invite-plan');
        $this->assertDatabaseHas('notification_deliveries', ['user_id' => $advocate->id, 'kind' => 'subscription.plan_invitation']);

        // The other advocate does not even see the plan at preview (not invited: 404, no name or price; KNOWN_ISSUES #185).
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($other))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $invitation->uuid])->assertNotFound()
            ->assertJsonMissingPath('data.plan');

        $this->asAdmin($admin);
        $this->deleteJson("/api/v1/admin/plans/{$invitation->uuid}/invitations/{$invite}")->assertOk()->assertJsonPath('data.valid', false);
        $this->assertSame(['public-plan'], $codes($advocate));
        $this->assertNotNull(PlanInvitation::query()->where('uuid', $invite)->first()->revoked_at);
    }

    public function test_existing_subscribers_without_a_version_are_pinned_before_the_terms_change(): void
    {
        $plan = $this->billingPlan(['price_minor' => 40000, 'limits' => ['clients' => 5]]);
        $advocate = $this->practiceOwner();
        $this->subscribe($advocate, $plan); // a Phase 11 row without a version
        $this->assertNull(Subscription::query()->where('user_id', $advocate->id)->first()->plan_version_id);

        $this->asAdmin($this->adminWith(['plans.view', 'plans.edit']));
        $this->patchJson("/api/v1/admin/plans/{$plan->uuid}", ['limits' => ['clients' => 50]])->assertOk()
            ->assertJsonPath('data.current_version.version', 2);

        $row = Subscription::query()->where('user_id', $advocate->id)->first();
        $this->assertSame(1, $row->planVersion->version);
        $this->assertSame(5, $row->terms()->limitValues()['clients']);
    }
}

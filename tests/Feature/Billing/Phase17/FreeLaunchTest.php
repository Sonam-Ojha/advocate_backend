<?php

namespace Tests\Feature\Billing\Phase17;

use App\Enums\ComplimentaryType;
use App\Models\BillingAudit;
use App\Models\NotificationDelivery;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\ComplimentaryAccessManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 D4: free launch — access status, settings, hidden plans, scheduled paid mode with advance notices. */
class FreeLaunchTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, Phase17BillingHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->enforceSubscriptions();
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> */
    private function kinds(User $user): array
    {
        return NotificationDelivery::query()->where('user_id', $user->id)->where('channel', 'in_app')
            ->where('category', 'subscription')->orderBy('id')->pluck('kind')->all();
    }

    public function test_free_launch_gives_full_access_without_a_trial_and_hides_plans(): void
    {
        $admin = $this->adminWith(['billing.view', 'billing.edit']);
        $this->asAdmin($admin);
        $this->putJson('/api/v1/admin/subscription-settings', ['free_launch_enabled' => true, 'plans_visible' => false])->assertOk()
            ->assertJsonPath('data.free_launch_active', true)->assertJsonPath('data.purchases_enabled', false);
        $this->assertTrue(BillingAudit::query()->where('type', 'subscription_settings_updated')->exists());

        $plan = $this->billingPlan();
        $advocate = $this->practiceOwner();
        $access = $this->access($advocate);
        $this->assertSame('free_launch', $access['status']);
        $this->assertSame('full', $access['mode']);
        $this->assertNotNull($access['free_launch']);
        $this->assertNull(Subscription::query()->where('user_id', $advocate->id)->first()); // no auto-trial

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/plans')->assertOk()
            ->assertJsonCount(0, 'data.plans')->assertJsonPath('data.plans_visible', false)->assertJsonPath('data.free_launch', true);
        // Hidden plans are not shown through the preview either (KNOWN_ISSUES #185).
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $plan->uuid])->assertNotFound();
        // Plans shown but purchases off: the preview is allowed and says why it cannot be bought.
        $this->billingSettings(['plans_visible' => true, 'purchases_enabled' => false]);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/plan-change/preview', ['plan' => $plan->uuid])->assertOk()
            ->assertJsonPath('data.refusal', 'purchases_disabled');
        $this->billingSettings(['plans_visible' => false, 'purchases_enabled' => null]);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/billing/trial')->assertUnprocessable()
            ->assertJsonPath('code', 'free_launch_active');
        // Writes work during free launch.
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', ['type' => 'individual', 'preferred_locale' => 'en', 'name' => 'Ravi Kumar', 'phone' => '+919811111111'])->assertCreated();

        // Free launch cannot be switched off at once.
        $this->asAdmin($admin);
        $this->putJson('/api/v1/admin/subscription-settings', ['free_launch_enabled' => false])->assertUnprocessable()
            ->assertJsonPath('code', 'use_paid_mode_schedule');
    }

    public function test_free_launch_entitlements_limit_features_when_enforced(): void
    {
        $this->billingSettings(['free_launch_enabled' => true, 'free_launch_entitlements' => ['features' => ['ai_assistant'], 'limits' => ['clients' => 1]]]);
        $advocate = $this->practiceOwner();
        $access = $this->access($advocate);
        $this->assertSame(['ai_assistant'], $access['features']);
        $this->assertSame(1, $access['limits']['clients']);

        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->postJson('/api/v1/clients', ['type' => 'individual', 'preferred_locale' => 'en', 'name' => 'Ravi Kumar', 'phone' => '+919811111111'])->assertCreated();
        $this->withHeaders($headers)->postJson('/api/v1/clients', ['type' => 'individual', 'preferred_locale' => 'en', 'name' => 'Sunita Rao', 'phone' => '+919822222222'])->assertStatus(402)
            ->assertJsonPath('code', 'plan_limit_reached');
        $this->withHeaders($headers)->getJson('/api/v1/billing/usage')->assertOk()
            ->assertJsonPath('data.status', 'free_launch')
            ->assertJsonPath('data.usage.clients.used', 1)->assertJsonPath('data.usage.clients.limit', 1)->assertJsonPath('data.usage.clients.remaining', 0);
    }

    public function test_paid_mode_is_scheduled_with_notices_and_then_free_launch_ends_without_charging_anyone(): void
    {
        $this->billingSettings(['free_launch_enabled' => true, 'paid_mode_notice_days' => [30, 7, 1]]);
        $free = $this->practiceOwner();
        $paid = $this->practiceOwner();
        $this->activatePlan($paid, $this->billingPlan(), Carbon::parse('2027-06-01 10:00', 'Asia/Kolkata'));
        $complimentary = $this->practiceOwner();
        $admin = $this->adminWith(['billing.view', 'billing.edit']);
        app(ComplimentaryAccessManager::class)->grant($complimentary, ComplimentaryType::Lifetime, null, 'Founding advocate', $admin);

        $this->asAdmin($admin, reauth: false);
        $this->postJson('/api/v1/admin/subscription-settings/paid-mode', ['starts_at' => '2027-01-31', 'reason' => 'Launch over'])->assertForbidden()
            ->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin);
        $this->postJson('/api/v1/admin/subscription-settings/paid-mode', ['starts_at' => '2026-12-01', 'reason' => 'Launch over'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/subscription-settings/paid-mode', ['starts_at' => '2027-01-31', 'reason' => 'Launch over'])->assertOk()
            ->assertJsonPath('data.free_launch_active', true);
        $this->assertNotNull($this->access($free)['free_launch']['paid_mode_starts_at']);

        $steps = [
            ['2026-12-20 10:00', []],                                // 42 days before: nothing
            ['2027-01-01 10:00', ['subscription.free_launch_ending']], // 30 days
            ['2027-01-01 11:00', []],                                // the hourly run again
            ['2027-01-24 10:00', ['subscription.free_launch_ending']], // 7 days
            ['2027-01-30 10:00', ['subscription.free_launch_ending']], // 1 day
            ['2027-01-31 01:00', ['subscription.free_launch_ended']],  // start
            ['2027-01-31 02:00', []],
        ];
        $expected = [];
        foreach ($steps as [$moment, $kinds]) {
            $this->freezeNow($moment);
            $this->artisan('legalworkspace:subscription-transitions')->assertSuccessful();
            $expected = [...$expected, ...$kinds];
            $this->assertSame($expected, $this->kinds($free), "at {$moment}");
        }
        // Paid and complimentary advocates were not told: they keep their access.
        $this->assertSame([], array_values(array_filter($this->kinds($paid), fn ($k) => str_starts_with($k, 'subscription.free_launch'))));
        $this->assertSame([], array_values(array_filter($this->kinds($complimentary), fn ($k) => str_starts_with($k, 'subscription.free_launch'))));

        $this->assertNotSame('free_launch', $this->access($free)['status']);
        $this->assertSame('active', $this->access($paid)['status']);
        $this->assertSame('complimentary', $this->access($complimentary)['status']);
        $this->assertDatabaseCount('payments', 0);
        $this->assertTrue(BillingAudit::query()->where('type', 'paid_mode_started')->exists());
        $this->asAdmin($admin);
        $this->getJson('/api/v1/admin/subscription-settings')->assertOk()->assertJsonPath('data.free_launch_enabled', false);
    }

    public function test_a_scheduled_paid_mode_can_be_cancelled(): void
    {
        $this->billingSettings(['free_launch_enabled' => true]);
        $admin = $this->adminWith(['billing.view', 'billing.edit']);
        $this->asAdmin($admin);
        $this->deleteJson('/api/v1/admin/subscription-settings/paid-mode', ['reason' => 'Not yet'])->assertUnprocessable();
        $this->postJson('/api/v1/admin/subscription-settings/paid-mode', ['starts_at' => '2027-02-01', 'reason' => 'Launch over'])->assertOk();
        $this->deleteJson('/api/v1/admin/subscription-settings/paid-mode', ['reason' => 'Extended launch'])->assertOk()
            ->assertJsonPath('data.paid_mode_starts_at', null)->assertJsonPath('data.free_launch_active', true);

        $this->asAdmin($this->adminWith(['billing.view']));
        $this->putJson('/api/v1/admin/subscription-settings', ['plans_visible' => true])->assertForbidden();
    }
}

<?php

namespace Tests\Feature\Billing;

use App\Enums\BillingAuditType;
use App\Models\BillingAudit;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 11: Super Admin — plans, settings, dashboard, subscribers, manual activation, payments and audit log. */
class BillingAdminTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_plans_are_created_edited_activated_and_deactivated_by_the_super_admin(): void
    {
        $admin = $this->bearer($this->superAdmin());

        // Nothing is seeded.
        $this->withHeaders($admin)->getJson('/api/v1/admin/billing/plans')->assertOk()
            ->assertJsonCount(0, 'data.plans')
            // Phase 17 D3 added the last six features.
            ->assertJsonPath('data.options.features', ['ai_assistant', 'legal_ai', 'chambers', 'networking', 'finance', 'community',
                'court_tracker', 'groups', 'case_referrals', 'finance_reports', 'advanced_analytics', 'legal_knowledge'])
            ->assertJsonPath('data.options.billing_cycles.2', ['key' => 'half_yearly', 'months' => 6]);

        $this->withHeaders($admin)->postJson('/api/v1/admin/billing/plans', [
            'code' => 'Bad Code', 'name' => '', 'billing_cycle' => 'weekly', 'price_minor' => 0, 'discount_percent' => 100,
            'features' => ['time_travel'], 'limits' => ['clients' => -1],
        ])->assertStatus(422)->assertJsonValidationErrors(['code', 'name', 'billing_cycle', 'price_minor', 'discount_percent', 'features.0', 'limits.clients'])
            ->assertJsonPath('errors.price_minor.0', 'The price field must be at least 100.'); // a readable field name, not "price minor"
        $this->withHeaders($admin)->postJson('/api/v1/admin/billing/plans', [
            'code' => 'x', 'name' => 'X', 'billing_cycle' => 'monthly', 'price_minor' => 100, 'discount_percent' => 0, 'features' => [], 'limits' => ['unknown' => 1],
        ])->assertStatus(422)->assertJsonValidationErrors('limits');

        foreach ([['monthly', 1, 49900], ['quarterly', 3, 139900], ['half_yearly', 6, 269900], ['yearly', 12, 499900]] as $i => [$cycle, $months, $price]) {
            $this->withHeaders($admin)->postJson('/api/v1/admin/billing/plans', [
                'code' => "pro-{$cycle}", 'name' => 'Professional', 'name_hi' => 'प्रोफेशनल', 'billing_cycle' => $cycle,
                'price_minor' => $price, 'discount_percent' => $cycle === 'yearly' ? 20 : 0,
                'features' => ['ai_assistant', 'legal_ai'], 'limits' => ['ai_daily_requests' => 50, 'clients' => null], 'sort_order' => $i,
            ])->assertCreated()
                ->assertJsonPath('data.duration_months', $months)->assertJsonPath('data.is_active', false)
                // Phase 17 D3 added the last seven limits.
                ->assertJsonPath('data.limits', ['ai_daily_requests' => 50, 'ai_monthly_requests' => null, 'active_cases' => null, 'clients' => null,
                    'storage_mb' => null, 'upload_mb' => null, 'ai_monthly_tokens' => null, 'chamber_members' => null, 'junior_advocates' => null,
                    'groups' => null, 'case_referrals_monthly' => null]);
        }
        $this->withHeaders($admin)->postJson('/api/v1/admin/billing/plans', [
            'code' => 'pro-monthly', 'name' => 'Duplicate', 'billing_cycle' => 'monthly', 'price_minor' => 100, 'discount_percent' => 0, 'features' => [],
        ])->assertStatus(422)->assertJsonValidationErrors('code');

        $yearly = SubscriptionPlan::query()->where('code', 'pro-yearly')->sole();
        $this->assertSame(399920, $yearly->netMinor());

        // New plans are inactive: advocates do not see them until they are activated.
        $advocate = $this->practiceOwner(['preferred_locale' => 'hi']);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/plans')->assertJsonCount(0, 'data.plans');
        $this->withHeaders($this->bearer($this->superAdmin()))->postJson("/api/v1/admin/billing/plans/{$yearly->uuid}/activate")->assertOk()->assertJsonPath('data.is_active', true);
        $this->withHeaders($this->bearer($advocate))->withHeader('Accept-Language', 'hi')->getJson('/api/v1/billing/plans')
            ->assertJsonCount(1, 'data.plans')->assertJsonPath('data.plans.0.name', 'प्रोफेशनल')->assertJsonPath('data.plans.0.payable_minor', 399920);

        // Editing: the code stays, a custom duration is kept.
        $this->withHeaders($this->bearer($this->superAdmin()))->patchJson("/api/v1/admin/billing/plans/{$yearly->uuid}", [
            'code' => 'renamed', 'name' => 'Professional Plus', 'billing_cycle' => 'yearly', 'duration_months' => 13,
            'price_minor' => 549900, 'discount_percent' => 10, 'features' => ['ai_assistant', 'legal_ai', 'chambers'], 'limits' => [],
        ])->assertOk()->assertJsonPath('data.code', 'pro-yearly')->assertJsonPath('data.duration_months', 13)
            ->assertJsonPath('data.name', 'Professional Plus')->assertJsonPath('data.features', ['ai_assistant', 'legal_ai', 'chambers']);

        // Deactivating hides the plan but an existing subscriber keeps it.
        $this->subscribe($advocate, $yearly->fresh());
        $this->withHeaders($this->bearer($this->superAdmin()))->postJson("/api/v1/admin/billing/plans/{$yearly->uuid}/deactivate")
            ->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.subscribers', 1);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/billing/plans')->assertJsonCount(0, 'data.plans');
        $this->assertSame($yearly->id, Subscription::query()->sole()->subscription_plan_id);

        $types = BillingAudit::query()->orderBy('id')->pluck('type')->map(fn ($t) => $t->value)->unique()->values()->all();
        $this->assertSame(['plan_created', 'plan_activated', 'plan_updated', 'plan_deactivated'], $types);
    }

    public function test_settings_switch_enforcement_and_every_change_is_audited(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/settings')->assertOk()
            ->assertJsonPath('data.saved', false)->assertJsonPath('data.enforcement_enabled', false)
            // Phase 17 D11: default reminder days 30, 15, 7, 3, 1 and 0 (the expiry date).
            ->assertJsonPath('data.grace_days', 3)->assertJsonPath('data.reminder_days', [30, 15, 7, 3, 1, 0]);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.enforced', false);

        $this->withHeaders($this->bearer($admin))->putJson('/api/v1/admin/billing/settings', [
            'enforcement_enabled' => true, 'trial_enabled' => true, 'trial_days' => 400, 'grace_days' => 3, 'reminder_days' => [3, 3],
        ])->assertStatus(422)->assertJsonValidationErrors(['trial_days', 'reminder_days.0']);

        $this->withHeaders($this->bearer($admin))->putJson('/api/v1/admin/billing/settings', [
            'enforcement_enabled' => true, 'trial_enabled' => true, 'trial_days' => 30, 'grace_days' => 5, 'reminder_days' => [1, 10, 5],
        ])->assertOk()->assertJsonPath('data.saved', true)->assertJsonPath('data.enforcement_enabled', true)
            ->assertJsonPath('data.trial_days', 30)->assertJsonPath('data.reminder_days', [10, 5, 1]);

        // Enforcement applies from the advocate's next request, with the configured trial.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.enforced', true)->assertJsonPath('data.subscription.status', 'trial')->assertJsonPath('data.subscription.days_left', 30);

        $entry = BillingAudit::query()->where('type', BillingAuditType::SettingsUpdated)->sole();
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame(['from' => false, 'to' => true], $entry->properties['changes']['enforcement_enabled']);
        $this->assertSame(['from' => 3, 'to' => 5], $entry->properties['changes']['grace_days']);

        // Switching enforcement off gives everyone full access again.
        $this->withHeaders($this->bearer($admin))->putJson('/api/v1/admin/billing/settings', [
            'enforcement_enabled' => false, 'trial_enabled' => true, 'trial_days' => 30, 'grace_days' => 5, 'reminder_days' => [10, 5, 1],
        ])->assertOk();
        Carbon::setTestNow(now()->addDays(60));
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')
            ->assertJsonPath('data.subscription.mode', 'full')->assertJsonPath('data.subscription.status', 'expired');
    }

    public function test_dashboard_counts_subscribers_lists_upcoming_expirations_and_revenue(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $this->enforceSubscriptions(trial: false);
        $this->useMockGateway();
        $admin = $this->superAdmin();
        $plan = $this->billingPlan(['name' => 'Professional', 'price_minor' => 100000]);

        $active = $this->practiceOwner(['name' => 'Active Advocate']);
        $soon = $this->practiceOwner(['name' => 'Soon Advocate']);
        $trial = $this->practiceOwner(['name' => 'Trial Advocate']);
        $grace = $this->practiceOwner(['name' => 'Grace Advocate']);
        $expired = $this->practiceOwner(['name' => 'Expired Advocate']);
        $lifetime = $this->practiceOwner(['name' => 'Lifetime Advocate']);
        $temporary = $this->practiceOwner(['name' => 'Temporary Advocate', 'phone' => '+919822200007']);
        $this->practiceOwner(['name' => 'Nothing Advocate']);

        $this->subscribe($active, $plan, now()->addMonths(6));
        $this->subscribe($soon, $plan, now()->addDays(5));
        $this->trial($trial, now()->addDays(2));
        $this->subscribe($grace, $plan, now()->subDay());
        $this->subscribe($expired, $plan, now()->subDays(20));
        // Complimentary users are not "upcoming expirations", even with a subscription that ends soon.
        $this->subscribe($lifetime, $plan, now()->addDays(4));
        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/billing/subscribers/{$lifetime->uuid}/complimentary", ['type' => 'lifetime', 'reason' => 'Advisor'])->assertCreated();
        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/billing/subscribers/{$temporary->uuid}/complimentary", ['type' => 'temporary', 'expires_at' => '2027-01-31', 'reason' => 'Pilot'])->assertCreated();

        // One paid and one failed payment.
        $this->mockWebhook($this->checkout($active, $plan))->assertOk();
        $this->mockWebhook($this->checkout($soon, $plan), false)->assertOk();

        $overview = $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/overview')->assertOk();
        $this->assertSame([
            'advocates' => 8, 'complimentary_lifetime' => 1, 'complimentary_temporary' => 1, 'trial' => 1, 'active' => 2,
            'grace' => 1, 'expired' => 1, 'none' => 1, 'subscriptions' => 5,
        ], $overview->json('data.counts'));
        $this->assertSame(['Trial Advocate', 'Soon Advocate'], array_column(array_column($overview->json('data.upcoming'), 'user'), 'name'));
        $overview->assertJsonPath('data.upcoming.0.days_left', 2)
            ->assertJsonPath('data.revenue.total_minor', 100000)->assertJsonPath('data.revenue.this_month_minor', 100000)
            ->assertJsonPath('data.revenue.paid_payments', 1)->assertJsonPath('data.revenue.failed_payments', 1)
            ->assertJsonPath('data.revenue.by_month.5', ['month' => '2026-12', 'amount_minor' => 100000, 'payments' => 1])
            ->assertJsonPath('data.settings.enforcement_enabled', true);

        // Filters and search.
        $names = fn (string $query) => array_column($this->withHeaders($this->bearer($admin))->getJson("/api/v1/admin/billing/subscribers?{$query}")->assertOk()->json('data.items'), 'name');
        $this->assertSame(['Grace Advocate'], $names('status=grace'));
        $this->assertSame(['Expired Advocate'], $names('status=expired'));
        $this->assertSame(['Lifetime Advocate'], $names('status=complimentary_lifetime'));
        $this->assertSame(['Temporary Advocate'], $names('status=complimentary_temporary'));
        $this->assertSame(['Nothing Advocate'], $names('status=none'));
        $this->assertSame(['Active Advocate', 'Soon Advocate'], $names('status=active'));
        $this->assertSame(['Temporary Advocate'], $names('search=98222'));
        $this->assertSame(['Soon Advocate'], $names('search=soon'));
        $this->assertCount(5, $names('plan='.$plan->uuid));
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/subscribers?status=unknown')->assertStatus(422);

        // Listing advocates never starts a trial or changes anyone's state.
        $this->assertSame(6, Subscription::query()->count());

        // Payment history with filters.
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/payments')->assertOk()->assertJsonPath('data.pagination.total', 2);
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/payments?status=failed&search=soon')->assertOk()
            ->assertJsonPath('data.pagination.total', 1)->assertJsonPath('data.items.0.user.name', 'Soon Advocate')->assertJsonPath('data.items.0.failure_code', 'payment_declined');
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/billing/payments?from=2027-01-01')->assertOk()->assertJsonPath('data.pagination.total', 0);
    }

    public function test_manual_activation_and_extension_need_a_reason_and_restore_access(): void
    {
        $this->freezeNow('2026-12-10 10:00');
        $this->enforceSubscriptions(trial: false);
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $plan = $this->billingPlan(['duration_months' => 6]);
        $base = "/api/v1/admin/billing/subscribers/{$advocate->uuid}";

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertJsonPath('data.subscription.mode', 'read_only');

        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription/extend", ['ends_at' => '2027-01-01', 'reason' => 'Nothing to extend'])
            ->assertStatus(422)->assertJsonPath('code', 'no_subscription');
        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription", ['plan' => $plan->uuid])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription", ['plan' => $plan->uuid, 'ends_at' => '2026-12-01', 'reason' => 'Paid by cheque'])
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');

        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription", ['plan' => $plan->uuid, 'reason' => 'Paid by cheque no. 1042'])
            ->assertOk()->assertJsonPath('data.access.status', 'active')->assertJsonPath('data.subscription.source', 'manual')
            ->assertJsonPath('data.audit.0.type', 'subscription_activated')->assertJsonPath('data.audit.0.properties.reason', 'Paid by cheque no. 1042')
            ->assertJsonPath('data.audit.0.actor.uuid', $admin->uuid);
        $this->assertSame('2027-06-10', Subscription::query()->sole()->ends_at->setTimezone('Asia/Kolkata')->toDateString());

        // The advocate has full access on the next request.
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/clients', ['name' => 'Asha Verma', 'type' => 'individual', 'preferred_locale' => 'en'])->assertCreated();

        // Extension: only to a later date.
        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription/extend", ['ends_at' => '2027-05-01', 'reason' => 'Earlier'])
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription/extend", ['ends_at' => '2027-07-31', 'reason' => 'Compensation for downtime'])
            ->assertOk()->assertJsonPath('data.audit.0.type', 'subscription_extended');
        $this->assertSame('2027-07-31 23:59', Subscription::query()->sole()->ends_at->setTimezone('Asia/Kolkata')->format('Y-m-d H:i'));

        // An explicit end date on activation.
        $this->withHeaders($this->bearer($admin))->postJson("{$base}/subscription", ['plan' => $plan->uuid, 'ends_at' => '2028-12-31', 'reason' => 'Two-year agreement'])->assertOk();
        $this->assertSame('2028-12-31', Subscription::query()->sole()->ends_at->setTimezone('Asia/Kolkata')->toDateString());

        // The detail page shows account data and billing history only: no practice data.
        $detail = $this->withHeaders($this->bearer($admin))->getJson($base)->assertOk();
        $this->assertSame(['user', 'access', 'subscription', 'complimentary', 'payments', 'audit'], array_keys($detail->json('data')));
        $this->assertSame(['uuid', 'name', 'email', 'phone', 'status'], array_keys($detail->json('data.user')));
        $this->assertStringNotContainsString('Asha Verma', $detail->getContent());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_billing_translations_have_the_same_keys_in_english_and_hindi(): void
    {
        $keys = function (array $lines, string $prefix = '') use (&$keys): array {
            $out = [];
            foreach ($lines as $key => $value) {
                $out = is_array($value) ? [...$out, ...$keys($value, "{$prefix}{$key}.")] : [...$out, "{$prefix}{$key}"];
            }
            sort($out);

            return $out;
        };

        $en = require lang_path('en/billing.php');
        $hi = require lang_path('hi/billing.php');
        $this->assertSame($keys($en), $keys($hi));
        $this->assertTrue(File::exists(lang_path('hi/notifications.php')));
        $this->assertSame(
            $keys((require lang_path('en/notifications.php'))['subscription']),
            $keys((require lang_path('hi/notifications.php'))['subscription']),
        );
    }
}

<?php

namespace Tests\Feature\BusinessMetrics;

use App\Enums\BillingCycle;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\BusinessMetrics\PaidCoverage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 17 group D2 (§18, D15): MRR / ARR on monthly, quarterly, yearly and custom-day terms; movements from the lifecycle
 * history; churn, retention, conversion, ARPU / ARPPU / LTV; `insufficient_data` instead of invented figures.
 */
class SubscriptionMetricsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, BusinessMetricsTestHelpers, PracticeTestHelpers, RefreshDatabase;

    /** @var array<string, SubscriptionPlan> */
    private array $plans = [];

    /** @var array<string, User> */
    private array $users = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00');
        config(['legalworkspace.analytics.currency' => 'INR', 'legalworkspace.analytics.timezone' => 'Asia/Kolkata', 'legalworkspace.analytics.test_gateways' => ['mock']]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function advocate(string $key, string $createdAt = '2026-09-01 00:00:00'): User
    {
        return $this->users[$key] = $this->practiceOwner(['created_at' => $createdAt]);
    }

    private function seedTerms(): void
    {
        $this->plans = [
            'M' => $this->billingPlan(['name' => 'Monthly']),
            'Q' => $this->billingPlan(['name' => 'Quarterly', 'billing_cycle' => BillingCycle::Quarterly, 'duration_months' => 3, 'price_minor' => 270000]),
            'Y' => $this->billingPlan(['name' => 'Yearly', 'billing_cycle' => BillingCycle::Yearly, 'duration_months' => 12, 'price_minor' => 1200000]),
            'C' => $this->billingPlan(['name' => 'Forty-five days', 'billing_cycle' => BillingCycle::Custom, 'duration_months' => 1, 'price_minor' => 91312]),
            'B' => $this->billingPlan(['name' => 'Basic', 'price_minor' => 49900]),
        ];
        $p = $this->plans;
        $this->paidTerm($this->advocate('m'), $p['M'], 99900, '2026-10-15 00:00:00', '2026-11-15 00:00:00');
        $this->paidTerm($this->users['m'], $p['M'], 99900, '2026-11-15 00:00:00', '2026-12-15 00:00:00', ['purpose' => 'renewal']);
        $this->paidTerm($this->advocate('q'), $p['Q'], 270000, '2026-10-01 00:00:00', '2027-01-01 00:00:00');
        $this->paidTerm($this->advocate('c', '2026-11-05 00:00:00'), $p['C'], 91312, '2026-11-10 00:00:00', '2026-12-25 00:00:00',
            ['snapshot' => ['duration_unit' => 'days', 'duration_days' => 45, 'duration_months' => 0]]);
        $this->paidTerm($this->advocate('y'), $p['Y'], 1416000, '2026-06-01 00:00:00', '2027-06-01 00:00:00', ['base_minor' => 1200000, 'tax_minor' => 216000]);
        $this->paidTerm($this->advocate('x'), $p['M'], 99900, '2026-10-20 00:00:00', '2026-11-20 00:00:00'); // not renewed: churns
        $this->paidTerm($this->advocate('d'), $p['M'], 99900, '2026-10-25 00:00:00', '2026-11-25 00:00:00');
        $this->paidTerm($this->users['d'], $p['B'], 49900, '2026-11-25 00:00:00', '2026-12-25 00:00:00', ['purpose' => 'renewal']); // downgrade
        // Never recurring revenue: a fully refunded payment, a sandbox payment, complimentary and trial access.
        $this->paidTerm($this->advocate('r'), $p['M'], 99900, '2026-10-20 00:00:00', '2026-12-20 00:00:00', ['status' => 'refunded']);
        $this->paidTerm($this->advocate('t'), $p['M'], 99900, '2026-10-20 00:00:00', '2026-12-20 00:00:00', ['gateway' => 'mock']);
        $comp1 = $this->advocate('comp1');
        $comp2 = $this->advocate('comp2');
        $grant = fn (User $u, string $type, ?string $expires, string $at, ?string $revoked = null) => DB::table('complimentary_accesses')->insert([
            'uuid' => (string) Str::uuid(), 'user_id' => $u->id, 'type' => $type, 'starts_at' => $at, 'expires_at' => $expires, 'reason' => 'Test',
            'revoked_at' => $revoked, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $grant($comp1, 'lifetime', null, '2026-10-01 00:00:00');
        $grant($comp1, 'temporary', '2027-03-01 00:00:00', '2026-10-02 00:00:00', '2026-11-10 00:00:00'); // revoked
        $grant($comp2, 'temporary', '2027-01-01 00:00:00', '2026-11-03 00:00:00');

        // Trials: tr converts, tr2 does not.
        $tr = $this->advocate('tr', '2026-11-05 00:00:00');
        $tr2 = $this->advocate('tr2', '2026-11-08 00:00:00');
        $this->event($tr, null, 'trial', 'trial_started', '2026-11-05 10:00:00');
        $this->event($tr2, null, 'trial', 'trial_started', '2026-11-08 10:00:00');
        DB::table('subscriptions')->where('user_id', $tr->id)->update(['trial_started_at' => '2026-11-05 10:00:00']);
        DB::table('subscriptions')->where('user_id', $tr2->id)->update(['trial_started_at' => '2026-11-08 10:00:00', 'ends_at' => '2026-12-22 10:00:00']);
        $this->paidTerm($tr, $p['M'], 99900, '2026-11-20 00:00:00', '2026-12-20 00:00:00');
        $this->event($tr, 'trial', 'active', 'activated', '2026-11-20 00:00:00');

        // Lifecycle history (group A): x expires after grace, r is cancelled, q asks to cancel at the period end.
        $this->event($this->users['x'], 'active', 'grace', 'period_ended', '2026-11-20 01:00:00');
        $this->event($this->users['x'], 'grace', 'expired', 'grace_ended', '2026-11-23 01:00:00');
        $this->event($this->users['r'], 'active', 'cancelled', 'cancelled_at_period_end', '2026-11-21 01:00:00');
        $this->event($this->users['q'], 'active', 'active', 'cancel_requested', '2026-11-12 01:00:00');
        $this->event($this->users['q'], 'active', 'active', 'cancel_requested', '2026-11-13 01:00:00'); // counted once
    }

    private function metrics(string $query = 'from=2026-11-01&to=2026-11-30'): array
    {
        return $this->asAdmin($this->adminWith(['analytics.view']))->getJson('/api/v1/admin/analytics/subscription-metrics?'.$query)->assertOk()->json('data');
    }

    public function test_mrr_arr_and_movements_on_monthly_quarterly_yearly_and_custom_terms(): void
    {
        $this->seedTerms();
        $data = $this->metrics();

        $custom = 91312 / (45 / PaidCoverage::DAYS_PER_MONTH);
        $mrrEnd = (int) round(99900 + 90000 + $custom + 100000 + 99900 + 49900);
        $r = $data['recurring'];
        $this->assertSame(489700, $r['mrr_start_minor']); // m, q, y, x, d
        $this->assertSame($mrrEnd, $r['mrr_minor']);
        $this->assertSame(12 * $mrrEnd, $r['arr_minor']);
        $this->assertSame(5, $r['paid_subscribers_start']);
        $this->assertSame(6, $r['active_paid_subscribers']);
        $this->assertSame([['month' => '2026-11', 'mrr_minor' => $mrrEnd]], array_map(fn ($s) => ['month' => $s['month'], 'mrr_minor' => $s['mrr_minor']], $r['series']));
        $this->assertSame(['free_plans', 'trials', 'free_launch', 'complimentary', 'test_gateways'], $data['excluded_from_recurring_revenue']);
        $this->assertSame('subscription_events', $data['basis']['cancelled_and_expired']);
        $this->assertSame('payments_and_invoices', $data['basis']['recurring_revenue']);

        // Collected cash is reported beside, not as recurring revenue: the November payments (renewals, c and tr).
        $this->assertSame(99900 + 91312 + 49900 + 99900, $data['collected']['collected_minor']);

        $this->assertSame(['new' => 2, 'renewed' => 2, 'upgraded' => 0, 'other_paid' => 0, 'cancelled' => 1, 'cancel_requests' => 1, 'expired' => 1,
            'trials_expired' => 0], $data['movements']);

        $c = $data['churn'];
        $this->assertSame(1, $c['churned_subscribers']);
        $this->assertEquals(['value' => 20.0, 'status' => 'ready', 'reason' => null], $c['subscriber_churn']);
        $this->assertEquals(80.0, $c['subscriber_retention']['value']);
        $this->assertEquals(round(149900 * 100 / 489700, 1), $c['revenue_churn']['value']); // x lost + d's contraction
        $this->assertEquals(round(339700 * 100 / 489700, 1), $c['net_revenue_retention']['value']);

        $u = $data['per_user'];
        $this->assertSame(12, $u['advocates']);
        $this->assertSame((int) round($mrrEnd / 12), $u['arpu']['value']);
        $arppu = (int) round($mrrEnd / 6);
        $this->assertSame($arppu, $u['arppu']['value']);
        $monthlyChurn = 1 - (0.8 ** (PaidCoverage::DAYS_PER_MONTH / 30));
        $this->assertSame((int) round($arppu / $monthlyChurn), $u['ltv']['value']);
        $this->assertSame('estimated', $u['ltv']['label']);

        $t = $data['trials'];
        $this->assertSame(2, $t['started']);
        $this->assertSame(1, $t['converted']);
        $this->assertEquals(50.0, $t['conversion']['value']);
        $this->assertSame(1, $t['active_at_end']); // tr2 is still in its trial at the end of November
        $f = $data['conversion']['free_to_paid'];
        $this->assertSame([3, 2], [$f['registered'], $f['converted']]); // c, tr, tr2 registered in November
        $this->assertEquals(66.7, $f['value']);

        $plans = collect($data['plans'])->keyBy('plan_code');
        $this->assertSame(2, $plans[$this->plans['M']->code]['paid_subscribers']);
        $this->assertSame(199800, $plans[$this->plans['M']->code]['mrr_minor']);
        $this->assertSame(2, $plans[$this->plans['M']->code]['payments_in_range']);
        $this->assertSame(1, $plans[$this->plans['B']->code]['paid_subscribers']);
        $this->assertSame('Quarterly', $plans[$this->plans['Q']->code]['plan_name']);
        $this->assertSame(['lifetime_active' => 1, 'temporary_active' => 1, 'granted_in_range' => 1], $data['complimentary']);
    }

    public function test_plan_filter_and_custom_duration_normalisation(): void
    {
        $this->seedTerms();
        $quarterly = $this->metrics('from=2026-11-01&to=2026-11-30&plan='.$this->plans['Q']->code);
        $this->assertSame(90000, $quarterly['recurring']['mrr_minor']);
        $this->assertSame(1, $quarterly['recurring']['active_paid_subscribers']);
        $custom = $this->metrics('from=2026-11-01&to=2026-11-30&plan='.$this->plans['C']->code);
        $this->assertSame((int) round(91312 * PaidCoverage::DAYS_PER_MONTH / 45), $custom['recurring']['mrr_minor']);
        $this->assertNull($custom['churn']['subscriber_churn']['value']);
        $this->assertSame('no_paid_subscribers_at_start', $custom['churn']['subscriber_churn']['reason']);

        // A term without a snapshot duration falls back to its invoice period (90 days ≈ 2.96 months).
        $plan = $this->billingPlan();
        $this->paidTerm($this->advocate('z'), $plan, 300000, '2026-11-01 00:00:00', '2027-01-30 00:00:00',
            ['snapshot' => ['duration_months' => null]]);
        $z = $this->metrics('from=2026-11-01&to=2026-11-30&plan='.$plan->code);
        $this->assertSame((int) round(300000 / (90 / PaidCoverage::DAYS_PER_MONTH)), $z['recurring']['mrr_minor']);
    }

    public function test_insufficient_data_is_reported_never_invented(): void
    {
        $empty = $this->metrics();
        $this->assertSame(0, $empty['recurring']['mrr_minor']);
        $this->assertSame(['value' => null, 'status' => 'insufficient_data', 'reason' => 'no_paid_subscribers_at_start'], $empty['churn']['subscriber_churn']);
        $this->assertSame('no_paid_subscribers_at_start', $empty['churn']['revenue_churn']['reason']);
        $this->assertSame('no_paid_subscribers', $empty['per_user']['ltv']['reason']);
        $this->assertSame('no_paid_subscribers', $empty['per_user']['arppu']['reason']);
        $this->assertSame('no_trials_started', $empty['trials']['conversion']['reason']);
        $this->assertSame('no_registrations', $empty['conversion']['free_to_paid']['reason']);

        // Two months of history only: churn is known, lifetime value is not.
        $plan = $this->billingPlan();
        $this->paidTerm($this->advocate('a'), $plan, 99900, '2026-10-01 00:00:00', '2026-12-31 00:00:00', ['snapshot' => ['duration_months' => 3]]);
        $this->paidTerm($this->advocate('b'), $plan, 99900, '2026-10-05 00:00:00', '2026-11-05 00:00:00');
        $short = $this->metrics();
        $this->assertEquals(50.0, $short['churn']['subscriber_churn']['value']);
        $this->assertNull($short['per_user']['ltv']['value']);
        $this->assertSame('less_than_3_months_history', $short['per_user']['ltv']['reason']);

        // Enough history but nobody left: no churn, no lifetime value.
        $steady = $this->metrics('from=2026-11-10&to=2026-11-30');
        $this->assertEquals(0.0, $steady['churn']['subscriber_churn']['value']);
        $this->assertSame('less_than_3_months_history', $steady['per_user']['ltv']['reason']);
        $this->paidTerm($this->advocate('old'), $plan, 99900, '2026-06-01 00:00:00', '2026-07-01 00:00:00');
        $this->assertSame('no_churn_observed', $this->metrics('from=2026-11-10&to=2026-11-30')['per_user']['ltv']['reason']);
    }

    public function test_without_the_lifecycle_history_counts_come_from_current_rows(): void
    {
        $this->seedTerms();
        Schema::drop('subscription_events');
        DB::table('subscriptions')->where('user_id', $this->users['x']->id)->update(['status' => 'expired', 'subscription_plan_id' => $this->plans['M']->id,
            'ends_at' => '2026-11-20 00:00:00']);
        $data = $this->metrics();
        $this->assertSame('subscriptions_current_status', $data['basis']['cancelled_and_expired']);
        $this->assertSame('subscriptions_current_status', $data['trials']['active_basis']);
        $this->assertSame(1, $data['movements']['expired']);
        $this->assertSame(489700, $data['recurring']['mrr_start_minor']); // recurring revenue does not depend on the history
    }

    public function test_export_needs_permission_and_reauth(): void
    {
        $this->seedTerms();
        $exporter = $this->adminWith(['analytics.view', 'analytics.export']);
        $csv = $this->asAdmin($exporter)->get('/api/v1/admin/analytics/subscription-metrics/export?from=2026-11-01&to=2026-11-30')->assertOk()->streamedContent();
        $this->assertStringStartsWith('metric,value,unit,status,reason', $csv);
        $this->assertStringContainsString("mrr_start_minor,489700,INR,ready,\n", $csv);
        $this->assertStringContainsString('ltv_minor_estimated,', $csv);
        $this->asAdmin($exporter, reauth: false)->get('/api/v1/admin/analytics/subscription-metrics/export')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($this->adminWith(['analytics.view']))->get('/api/v1/admin/analytics/subscription-metrics/export')->assertForbidden();
        $this->asAdmin($this->adminWith(['reports.view']))->getJson('/api/v1/admin/analytics/subscription-metrics')->assertForbidden()->assertJsonPath('meta.permission', 'analytics.view');
    }
}

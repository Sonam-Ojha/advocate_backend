<?php

namespace Tests\Feature\BusinessMetrics;

use App\Models\AdminAuditLog;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 group D2 (§17, D15): revenue math, test data apart, timezone days, previous period, filters, drill-down, export. */
class RevenueDashboardTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, BusinessMetricsTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private SubscriptionPlan $planA;

    private SubscriptionPlan $planB;

    /** @var array<string, int> */
    private array $ids = [];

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

    private function seedPayments(): void
    {
        $this->planA = $this->billingPlan(['name' => 'Professional']);
        $this->planB = $this->billingPlan(['name' => 'Basic']);
        $u1 = $this->practiceOwner(['email' => 'first.advocate@example.test']);
        $u2 = $this->practiceOwner();
        $u3 = $this->practiceOwner();
        $a = $this->planA;
        $b = $this->planB;
        $this->ids = [
            'p1' => $this->pay($u1, $a, 108000, '2026-12-02 10:00:00', ['base_minor' => 100000, 'discount_minor' => 10000, 'tax_minor' => 18000]),
            'p2' => $this->pay($u2, $b, 50000, '2026-12-05 10:00:00', ['snapshot' => ['name' => '=HYPERLINK("x")']]),
            // 19:00 UTC on 30 November is 00:30 on 1 December in India: inside the range.
            'p3' => $this->pay($u3, $a, 10000, '2026-11-30 19:00:00'),
            'p4' => $this->pay($u1, $a, 99900, '2026-12-03 10:00:00', ['gateway' => 'mock']),
            'p5' => $this->pay($u2, $b, 20000, '2026-12-04 10:00:00', ['status' => 'failed', 'failure_code' => 'card_declined']),
            'p6' => $this->pay($u2, $b, 20000, '2026-12-04 11:00:00', ['status' => 'cancelled']),
            'p7' => $this->pay($u3, $b, 20000, '2026-12-06 10:00:00', ['status' => 'created']),
            'p8' => $this->pay($u3, $a, 5000, '2026-12-06 10:00:00', ['currency' => 'USD']),
            'p9' => $this->pay($u2, $a, 40000, '2026-11-25 10:00:00'),
            'p10' => $this->pay($u3, $a, 60000, '2026-12-07 10:00:00', ['status' => 'partially_refunded']),
            'p11' => $this->pay($u2, $a, 70000, '2026-12-11 10:00:00'), // after the range
        ];
        $this->refund($this->ids['p10'], 20000, 'succeeded', '2026-12-08 10:00:00');
        $this->refund($this->ids['p10'], 5000, 'failed', '2026-12-08 11:00:00');
        $this->refund($this->ids['p4'], 99900, 'succeeded', '2026-12-09 10:00:00');
    }

    private function analyst(array $extra = []): User
    {
        return $this->adminWith(['analytics.view', ...$extra]);
    }

    public function test_revenue_totals_follow_the_formulas_and_keep_test_payments_apart(): void
    {
        $this->seedPayments();
        $data = $this->asAdmin($this->analyst())->getJson('/api/v1/admin/analytics/revenue?from=2026-12-01&to=2026-12-10')->assertOk()->json('data');

        $this->assertSame('collected_cash', $data['basis']);
        $this->assertSame('ready', $data['refunds_status']);
        $t = $data['totals'];
        $this->assertSame(220000, $t['gross_minor']);
        $this->assertSame(10000, $t['discounts_minor']);
        $this->assertSame(18000, $t['tax_minor']);
        $this->assertSame(228000, $t['collected_minor']);
        $this->assertSame(20000, $t['refunds_minor']); // the failed refund is not money returned
        $this->assertSame(208000, $t['net_minor']);
        $this->assertSame(190000, $t['net_excluding_tax_minor']);
        $this->assertSame(4, $t['payments']);
        $this->assertSame(3, $t['paying_users']);
        $this->assertSame(69333, $t['arppu_minor']);

        // Test (sandbox) payments never reach the figures; they are reported apart.
        $this->assertSame(['label' => 'test', 'gateways' => ['mock'], 'payments' => 1, 'gross_minor' => 99900, 'collected_minor' => 99900,
            'refunds_minor' => 99900, 'net_minor' => 0], $data['test_data']);
        $this->assertSame(1, $data['other_currencies']['payments']);

        // Attempts created in the range (real gateways): 5 received, 1 failed, 1 cancelled, 1 still open.
        $this->assertSame(['total' => 8, 'succeeded' => 5, 'failed' => 1, 'cancelled' => 1, 'open' => 1, 'failed_amount_minor' => 20000,
            'success_rate_percent' => 83.3], $data['attempts']);

        // Previous period of the same length (21–30 November) and growth.
        $this->assertSame(['from' => '2026-11-21', 'to' => '2026-11-30', 'timezone' => 'Asia/Kolkata', 'days' => 10], $data['previous_range']);
        $this->assertSame(40000, $data['previous']['collected_minor']);
        $this->assertSame(1, $data['previous']['payments']);
        $this->assertEquals(470.0, $data['growth_percent']['collected']);
        $this->assertEquals(420.0, $data['growth_percent']['net']);
        $this->assertEquals(200.0, $data['growth_percent']['paying_users']);

        // Daily series in the platform timezone; refunds on the day the provider confirmed them.
        $this->assertSame('day', $data['interval']);
        $days = collect($data['series'])->keyBy('period');
        $this->assertCount(10, $days);
        $this->assertSame(10000, $days['2026-12-01']['collected_minor']);
        $this->assertSame(108000, $days['2026-12-02']['collected_minor']);
        $this->assertSame(0, $days['2026-12-03']['collected_minor']);
        $this->assertSame(-20000, $days['2026-12-08']['net_minor']);
        $this->assertSame(208000, collect($data['series'])->sum('net_minor'));

        // By plan (from the plan snapshot) and by provider.
        $plans = collect($data['by_plan'])->keyBy('plan_code');
        $this->assertEquals(['plan_code' => $this->planA->code, 'plan_name' => 'Professional', 'payments' => 3, 'collected_minor' => 178000,
            'refunds_minor' => 20000, 'net_minor' => 158000, 'share_percent' => 76.0], $plans[$this->planA->code]);
        $this->assertSame(50000, $plans[$this->planB->code]['net_minor']);
        $this->assertSame('=HYPERLINK("x")', $plans[$this->planB->code]['plan_name']);
        $this->assertEquals([['gateway' => 'razorpay', 'payments' => 4, 'collected_minor' => 228000, 'refunds_minor' => 20000, 'net_minor' => 208000,
            'share_percent' => 100.0]], $data['by_provider']);
    }

    public function test_intervals_plan_filter_and_empty_periods(): void
    {
        $this->seedPayments();
        $admin = $this->analyst();

        $weeks = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?from=2026-12-01&to=2026-12-10&interval=week')->assertOk()->json('data.series');
        $this->assertSame(['2026-11-30', '2026-12-07'], array_column($weeks, 'period'));
        $this->assertSame('2026-12-01', $weeks[0]['start']);
        $this->assertSame(168000, $weeks[0]['collected_minor']);
        $this->assertSame(40000, $weeks[1]['net_minor']);

        $months = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?from=2026-11-01&to=2026-12-31&interval=month')->json('data.series');
        $this->assertSame(['2026-11', '2026-12'], array_column($months, 'period'));
        $this->assertSame(40000, $months[0]['collected_minor']);
        $this->assertSame(298000, $months[1]['collected_minor']);
        $quarter = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?from=2026-11-01&to=2026-12-31&interval=quarter')->json('data.series');
        $this->assertSame([['2026-Q4', 338000]], array_map(fn ($r) => [$r['period'], $r['collected_minor']], $quarter));
        $year = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?from=2026-11-01&to=2026-12-31&interval=year')->json('data.series');
        $this->assertSame('2026', $year[0]['period']);

        $a = $this->asAdmin($admin)->getJson("/api/v1/admin/analytics/revenue?from=2026-12-01&to=2026-12-10&plan={$this->planA->code}")->json('data');
        $this->assertSame(178000, $a['totals']['collected_minor']);
        $this->assertSame(20000, $a['totals']['refunds_minor']);
        $this->assertSame(3, $a['totals']['payments']);
        $this->assertCount(1, $a['by_plan']);

        $empty = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?from=2026-10-01&to=2026-10-10')->json('data');
        $this->assertSame(0, $empty['totals']['net_minor']);
        $this->assertNull($empty['totals']['arppu_minor']);
        $this->assertNull($empty['attempts']['success_rate_percent']);
        $this->assertNull($empty['growth_percent']['net']);

        $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?interval=hour')->assertStatus(422);
        $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue?from=2026-12-10&to=2026-12-01')->assertStatus(422);
    }

    public function test_drill_down_lists_account_level_payment_records_with_masked_contacts(): void
    {
        $this->seedPayments();
        $admin = $this->analyst(['payments.view']);

        $list = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue/payments?from=2026-12-01&to=2026-12-10')->assertOk()->json('data');
        $this->assertSame(8, $list['pagination']['total']);
        $this->assertFalse(collect($list['items'])->contains('test', true));
        $first = collect($list['items'])->firstWhere('amount_minor', 108000);
        $this->assertNotSame('first.advocate@example.test', $first['account']['email']);
        $this->assertStringNotContainsString('first.advocate', (string) $first['account']['email']);
        $this->assertStringEndsWith('@example.test', (string) $first['account']['email']);
        $this->assertArrayNotHasKey('id', $first);
        $this->assertArrayNotHasKey('gateway_order_id', $first);
        $this->assertSame(20000, collect($list['items'])->firstWhere('status', 'partially_refunded')['refunded_minor']);

        $tests = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue/payments?from=2026-12-01&to=2026-12-10&test=only')->json('data');
        $this->assertSame(1, $tests['pagination']['total']);
        $this->assertTrue($tests['items'][0]['test']);
        $failed = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/revenue/payments?from=2026-12-01&to=2026-12-10&status=failed')->json('data');
        $this->assertSame('card_declined', $failed['items'][0]['failure_code']);
        $planB = $this->asAdmin($admin)->getJson("/api/v1/admin/analytics/revenue/payments?from=2026-12-01&to=2026-12-10&plan={$this->planB->code}&per_page=3")->json('data');
        $this->assertSame(['page' => 1, 'per_page' => 3, 'total' => 4, 'last_page' => 2], $planB['pagination']);

        // Figures without the payment records: the drill-down needs payments.view.
        $this->asAdmin($this->analyst())->getJson('/api/v1/admin/analytics/revenue/payments')->assertForbidden()->assertJsonPath('meta.permission', 'payments.view');
    }

    public function test_permissions_export_reauth_and_formula_guard(): void
    {
        $this->seedPayments();
        $exporter = $this->analyst(['analytics.export']);

        $csv = $this->asAdmin($exporter)->get('/api/v1/admin/analytics/revenue/export?from=2026-12-01&to=2026-12-10&section=plans')->assertOk()->streamedContent();
        $this->assertStringStartsWith('plan_code,plan_name,payments,collected_minor', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $csv);
        $series = $this->asAdmin($exporter)->get('/api/v1/admin/analytics/revenue/export?from=2026-12-01&to=2026-12-10')->assertOk();
        $this->assertStringContainsString('no-store', (string) $series->headers->get('Cache-Control'));
        $this->assertSame(11, substr_count(trim($series->streamedContent()), "\n") + 1); // header + 10 days
        $this->assertStringContainsString('-20000', $series->streamedContent()); // negative numbers stay numbers
        $this->assertTrue(AdminAuditLog::query()->where('action', 'analytics.revenue_export')->exists());

        $this->asAdmin($exporter, reauth: false)->get('/api/v1/admin/analytics/revenue/export')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($this->analyst())->get('/api/v1/admin/analytics/revenue/export')->assertForbidden()->assertJsonPath('meta.permission', 'analytics.export');
        $this->asAdmin($this->adminWith(['payments.view']))->getJson('/api/v1/admin/analytics/revenue')->assertForbidden()->assertJsonPath('meta.permission', 'analytics.view');
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/analytics/revenue')->assertForbidden();
    }
}

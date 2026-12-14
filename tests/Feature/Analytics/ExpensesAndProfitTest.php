<?php

namespace Tests\Feature\Analytics;

use App\Models\AdminAuditLog;
use App\Models\BusinessExpense;
use App\Models\User;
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

/** Phase 17 (D17, §22): business expenses (void + replace, never edit or delete), monthly totals, CSV export, profit math. */
class ExpensesAndProfitTest extends TestCase
{
    use AdminTestHelpers, AnalyticsTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00');
        config(['legalworkspace.analytics.currency' => 'INR']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function finance(): User
    {
        return $this->adminWith(['expenses.view', 'expenses.edit', 'expenses.export', 'analytics.view']);
    }

    /** @return array<string, string> uuid by label */
    private function seedExpenses(User $admin): array
    {
        $post = fn (array $body) => $this->asAdmin($admin)->postJson('/api/v1/admin/expenses', $body)->assertCreated()->json('data.uuid');
        $ids = [
            'hosting' => $post(['category' => 'hosting', 'amount_minor' => 50000, 'spent_on' => '2026-11-05', 'vendor' => '=HYPERLINK("http://x")', 'reference' => '+ref-1']),
            'ai' => $post(['category' => 'ai_providers', 'amount_minor' => 20000, 'spent_on' => '2026-12-03', 'vendor' => 'Model host']),
            'marketing' => $post(['category' => 'marketing', 'amount_minor' => 10000, 'spent_on' => '2026-12-04']),
            'database' => $post(['category' => 'database', 'amount_minor' => 7000, 'spent_on' => '2026-12-05']),
            'usd' => $post(['category' => 'software_subscriptions', 'amount_minor' => 100, 'currency' => 'usd', 'spent_on' => '2026-12-06']),
        ];
        $this->asAdmin($admin)->postJson("/api/v1/admin/expenses/{$ids['marketing']}/void", ['reason' => 'Entered twice'])->assertOk()->assertJsonPath('data.voided', true);
        $ids['database_fixed'] = $this->asAdmin($admin)->postJson("/api/v1/admin/expenses/{$ids['database']}/replace", [
            'reason' => 'Wrong amount', 'category' => 'database', 'amount_minor' => 8000, 'spent_on' => '2026-12-05',
        ])->assertCreated()->assertJsonPath('data.replaces', $ids['database'])->json('data.uuid');

        return $ids;
    }

    public function test_expenses_are_voided_and_replaced_never_edited_or_deleted(): void
    {
        $admin = $this->finance();
        $ids = $this->seedExpenses($admin);

        $old = BusinessExpense::query()->where('uuid', $ids['database'])->sole();
        $this->assertSame(7000, $old->amount_minor); // the amount stays as entered
        $this->assertNotNull($old->voided_at);
        $this->assertSame('Wrong amount', $old->void_reason);
        $this->assertSame(6, BusinessExpense::query()->count());
        $this->asAdmin($admin)->getJson("/api/v1/admin/expenses/{$ids['database']}")->assertOk()->assertJsonPath('data.replaced_by', $ids['database_fixed']);

        // Corrections of a voided row and edits / deletes are refused.
        $this->asAdmin($admin)->postJson("/api/v1/admin/expenses/{$ids['marketing']}/void", ['reason' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'expense_already_voided');
        $this->asAdmin($admin)->postJson("/api/v1/admin/expenses/{$ids['marketing']}/replace", ['reason' => 'x y z', 'category' => 'marketing', 'amount_minor' => 1, 'spent_on' => '2026-12-04'])->assertStatus(409);
        $this->asAdmin($admin)->patchJson("/api/v1/admin/expenses/{$ids['ai']}", ['amount_minor' => 1])->assertStatus(405);
        $this->asAdmin($admin)->deleteJson("/api/v1/admin/expenses/{$ids['ai']}")->assertStatus(405);
        $this->asAdmin($admin)->postJson("/api/v1/admin/expenses/{$ids['ai']}/void", [])->assertStatus(422);
        $this->asAdmin($admin)->postJson('/api/v1/admin/expenses', ['category' => 'rent', 'amount_minor' => 5, 'spent_on' => '2026-12-01'])->assertStatus(422);
        $this->asAdmin($admin)->postJson('/api/v1/admin/expenses', ['category' => 'other', 'amount_minor' => -5, 'spent_on' => '2026-12-01'])->assertStatus(422);
        $this->assertSame(6, BusinessExpense::query()->count());

        // Lists and filters.
        $list = fn (string $q) => $this->asAdmin($admin)->getJson('/api/v1/admin/expenses?'.$q)->assertOk()->json('data');
        $this->assertSame(4, $list('')['pagination']['total']);
        $this->assertSame(6, $list('status=all')['pagination']['total']);
        $this->assertSame(2, $list('status=voided')['pagination']['total']);
        $this->assertSame(1, $list('category=hosting')['pagination']['total']);
        $this->assertSame(3, $list('from=2026-12-01&to=2026-12-31')['pagination']['total']);
        $this->assertSame(1, $list('search=model')['pagination']['total']);
        $this->assertCount(11, $list('')['categories']);

        // Monthly totals: voided rows out, other currencies apart.
        $summary = $this->asAdmin($admin)->getJson('/api/v1/admin/expenses/summary?from=2026-11-01&to=2026-12-31')->assertOk()->json('data');
        $this->assertSame(78000, $summary['total_minor']);
        $this->assertSame([50000, 28000], array_column($summary['by_month'], 'total_minor'));
        $this->assertSame(8000, collect($summary['by_category'])->firstWhere('category', 'database')['total_minor']);
        $this->assertSame(0, collect($summary['by_category'])->firstWhere('category', 'marketing')['total_minor']);
        $this->assertSame([['currency' => 'USD', 'total_minor' => 100, 'entries' => 1]], $summary['other_currencies']);

        $actions = AdminAuditLog::query()->where('module', 'expenses')->pluck('action')->all();
        $this->assertSame(5, count(array_keys($actions, 'expenses.create')));
        $this->assertContains('expenses.void', $actions);
        $this->assertContains('expenses.replace', $actions);
    }

    public function test_csv_export_guards_formulas_and_needs_permission_and_reauth(): void
    {
        $admin = $this->finance();
        $this->seedExpenses($admin);

        $csv = $this->asAdmin($admin)->get('/api/v1/admin/expenses/export?status=all')->assertOk()->streamedContent();
        $this->assertStringStartsWith('uuid,spent_on,category,amount_minor', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x\"\")\"", $csv);
        $this->assertStringContainsString(",'+ref-1,", $csv);
        $this->assertStringContainsString(',voided,', $csv);
        $this->assertSame(7, substr_count(trim($csv), "\n") + 1); // header + 6 rows
        $this->assertTrue(AdminAuditLog::query()->where('action', 'expenses.export')->exists());

        config(['legalworkspace.admin.export_max_rows' => 2]);
        $this->assertSame(3, substr_count(trim($this->asAdmin($admin)->get('/api/v1/admin/expenses/export?status=all')->streamedContent()), "\n") + 1);

        $this->asAdmin($admin, reauth: false)->get('/api/v1/admin/expenses/export')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $editor = $this->adminWith(['expenses.view', 'expenses.edit']);
        $this->asAdmin($editor)->get('/api/v1/admin/expenses/export')->assertForbidden()->assertJsonPath('meta.permission', 'expenses.export');
        $viewer = $this->adminWith(['expenses.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/expenses')->assertOk();
        $this->asAdmin($viewer)->postJson('/api/v1/admin/expenses', ['category' => 'other', 'amount_minor' => 5, 'spent_on' => '2026-12-01'])->assertForbidden();
        $analyst = $this->adminWith(['analytics.view']);
        $this->asAdmin($analyst)->getJson('/api/v1/admin/expenses')->assertForbidden();
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/expenses')->assertForbidden();
    }

    public function test_profitability_is_net_revenue_minus_expenses_with_test_payments_apart(): void
    {
        $admin = $this->finance();
        $this->seedExpenses($admin);
        $plan = $this->billingPlan();
        $a = $this->practiceOwner();
        $this->paymentRow($a, $plan, 99900, 'razorpay', '2026-11-20 10:00:00');
        $this->paymentRow($a, $plan, 49900, 'razorpay', '2026-12-02 10:00:00');
        $this->paymentRow($a, $plan, 99900, 'mock', '2026-12-02 11:00:00');
        $this->paymentRow($a, $plan, 10000, 'razorpay', '2026-12-02 12:00:00', 'failed');
        $this->paymentRow($a, $plan, 5000, 'razorpay', '2026-12-02 12:00:00', 'paid', 'USD');
        $this->paymentRow($a, $plan, 70000, 'razorpay', '2027-01-02 12:00:00'); // outside the range

        $data = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/profitability?from=2026-11-01&to=2026-12-31')->assertOk()->json('data');
        $this->assertSame('estimated', $data['label']);
        $t = $data['totals'];
        $this->assertSame(149800, $t['gross_revenue_minor']);
        $this->assertSame(2, $t['payments']);
        $this->assertSame(Schema::hasTable('payment_refunds') ? 'ready' : 'not_available', $t['refunds_status']);
        $this->assertSame(149800, $t['net_revenue_minor']);
        $this->assertSame(78000, $t['expenses_minor']);
        $this->assertSame(71800, $t['operating_profit_minor']);
        $this->assertEquals(47.9, $t['margin_percent']);
        $this->assertSame(['label' => 'test', 'gateways' => ['mock'], 'payments' => 1, 'gross_minor' => 99900, 'refunds_minor' => 0], $data['test_data']);
        $this->assertSame(1, $data['other_currencies']['payments']);
        $months = collect($data['by_month'])->keyBy('month');
        $this->assertSame(49900, $months['2026-11']['operating_profit_minor']);
        $this->assertSame(21900, $months['2026-12']['operating_profit_minor']);
        $this->assertSame(99900, $months['2026-12']['test_revenue_minor']);

        // No revenue: margin is not a number.
        $empty = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/profitability?from=2026-10-01&to=2026-10-31')->json('data.totals');
        $this->assertNull($empty['margin_percent']);
        $this->assertSame(0, $empty['operating_profit_minor']);
    }

    public function test_succeeded_refunds_are_subtracted_from_net_revenue(): void
    {
        $admin = $this->finance();
        $plan = $this->billingPlan();
        $a = $this->practiceOwner();
        $real = $this->paymentRow($a, $plan, 100000, 'razorpay', '2026-12-02 10:00:00', 'partially_refunded');
        $test = $this->paymentRow($a, $plan, 50000, 'mock', '2026-12-02 10:00:00', 'refunded');
        // Rows of the real `payment_refunds` table (Phase 17 group B); only succeeded refunds count.
        $refund = fn (int $payment, string $gateway, int $amount, string $status, ?string $at) => [
            'uuid' => (string) Str::uuid(), 'payment_id' => $payment, 'user_id' => $a->id, 'gateway' => $gateway,
            'type' => 'partial', 'amount_minor' => $amount, 'currency' => 'INR', 'status' => $status, 'reason' => 'Test refund',
            'requested_at' => '2026-12-04 10:00:00', 'succeeded_at' => $at,
        ];
        DB::table('payment_refunds')->insert([
            $refund($real, 'razorpay', 30000, 'succeeded', '2026-12-05 10:00:00'),
            $refund($real, 'razorpay', 5000, 'failed', null),
            $refund($test, 'mock', 50000, 'succeeded', '2026-12-05 10:00:00'),
        ]);

        $data = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/profitability?from=2026-12-01&to=2026-12-31')->assertOk()->json('data');
        $this->assertSame(100000, $data['totals']['gross_revenue_minor']);
        $this->assertSame(30000, $data['totals']['refunds_minor']);
        $this->assertSame(70000, $data['totals']['net_revenue_minor']);
        $this->assertSame(50000, $data['test_data']['refunds_minor']);
        $this->assertSame(30000, $data['by_month'][0]['refunds_minor']);
    }
}

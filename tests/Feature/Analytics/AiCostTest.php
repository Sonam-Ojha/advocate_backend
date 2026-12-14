<?php

namespace Tests\Feature\Analytics;

use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AiModelPrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (D16, §21): estimated AI cost from token prices and infrastructure estimates, reported cost apart, thresholds. */
class AiCostTest extends TestCase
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

    private const URL = '/api/v1/admin/analytics/ai-cost';

    public function test_estimated_cost_uses_dated_prices_infrastructure_spread_and_keeps_reported_cost_apart(): void
    {
        $admin = $this->adminWith(['analytics.view', 'ai.edit']);
        $paying = $this->practiceOwner();
        $sandbox = $this->practiceOwner();
        $plan = $this->billingPlan(['code' => 'pro']);
        $this->subscribe($paying, $plan);
        $this->subscribe($sandbox, $plan);
        $this->paymentRow($paying, $plan, 99900, 'razorpay', '2026-11-20 10:00:00');
        $this->paymentRow($sandbox, $plan, 99900, 'mock', '2026-11-20 10:00:00');

        $price = fn (array $body) => $this->asAdmin($admin)->postJson(self::URL.'/prices', $body);
        $price(['provider' => 'claude', 'model' => 'claude-x', 'input_minor_per_million' => 30000, 'output_minor_per_million' => 150000, 'effective_from' => '2026-01-01'])->assertCreated();
        $price(['provider' => 'claude', 'input_minor_per_million' => 10000, 'output_minor_per_million' => 10000, 'effective_from' => '2026-01-01'])->assertCreated();
        // A new price closes the open one the day before.
        $price(['provider' => 'claude', 'model' => 'claude-x', 'input_minor_per_million' => 60000, 'output_minor_per_million' => 150000, 'effective_from' => '2026-12-06'])->assertCreated();
        $this->assertSame('2026-12-05', substr((string) AiModelPrice::query()->where('input_minor_per_million', 30000)->value('effective_until'), 0, 10));
        $price(['provider' => 'claude', 'model' => 'claude-x', 'input_minor_per_million' => 1, 'output_minor_per_million' => 1, 'effective_from' => '2026-12-04'])->assertStatus(422);
        $price(['provider' => 'claude', 'model' => 'claude-x', 'input_minor_per_million' => 1, 'output_minor_per_million' => 1, 'effective_from' => '2026-12-20', 'currency' => 'USD'])->assertStatus(422);

        $this->aiCall($paying, 'claude', 'claude-x', 100000, 20000, '2026-12-03 10:00:00', ['cost' => 0.5, 'cost_source' => 'estimate', 'currency' => 'USD']); // 3000 + 3000
        $this->aiCall($sandbox, 'claude', 'claude-x', 100000, 0, '2026-12-07 10:00:00');   // 6000 (new price)
        $this->aiCall(null, 'claude', 'other-model', 50000, 50000, '2026-12-04 10:00:00'); // provider default: 500 + 500
        $this->aiCall($paying, 'claude', 'claude-x', 0, 0, '2026-12-08 10:00:00', ['status' => 'failed', 'error_code' => 'timeout']);
        $this->aiCall($paying, 'openai', 'gpt-x', 1000, 1000, '2026-12-05 10:00:00');       // no price: unpriced
        $this->aiCall($paying, 'ollama', 'llama', 4000, 4000, '2026-12-02 10:00:00', ['cost' => 0, 'cost_source' => 'local', 'currency' => 'USD']);
        $this->aiCall($paying, 'ollama', 'llama', 4000, 4000, '2026-12-08 10:00:00', ['cost' => 0, 'cost_source' => 'local', 'currency' => 'USD']);
        $this->aiCall($paying, 'claude', 'claude-x', 999999, 999999, '2026-11-30 10:00:00'); // outside the range

        // Ollama is never assumed free: without an infrastructure estimate its cost is "not configured".
        $before = $this->asAdmin($admin)->getJson(self::URL.'?from=2026-12-01&to=2026-12-10')->assertOk()->json('data');
        $this->assertSame('not_configured', collect($before['by_provider'])->firstWhere('provider', 'ollama')['cost_status']);

        $this->asAdmin($admin)->postJson(self::URL.'/infrastructure', ['provider' => 'ollama', 'label' => 'GPU server', 'monthly_amount_minor' => 31000, 'effective_from' => '2026-12-01'])->assertCreated();
        $this->asAdmin($admin)->putJson(self::URL.'/settings', ['daily_threshold_minor' => 5000, 'monthly_threshold_minor' => null])->assertOk();

        $data = $this->asAdmin($admin)->getJson(self::URL.'?from=2026-12-01&to=2026-12-10')->assertOk()->json('data');
        $this->assertSame('estimated', $data['label']);
        $this->assertSame(['requests' => 7, 'succeeded' => 6, 'failed' => 1, 'conversation_turns' => 7, 'input_tokens' => 259000,
            'output_tokens' => 79000, 'unpriced_requests' => 1], $data['totals']);
        $e = $data['estimated'];
        $this->assertSame(13000, $e['token_cost_minor']);
        $this->assertSame(10000, $e['infrastructure_minor']); // 31000 / 31 days × 10 days
        $this->assertSame(23000, $e['total_minor']);
        $this->assertEquals(3285.7143, $e['per_request_minor']);
        $this->assertSame(1, $e['paying_users']); // the sandbox payer does not count
        $this->assertSame(23000, $e['per_paying_user_minor']);
        $this->assertSame(2300, $e['per_day_minor']);

        $ollama = collect($data['by_provider'])->firstWhere('provider', 'ollama');
        $this->assertSame(10000, $ollama['infrastructure_minor']);
        $this->assertEquals(5000, $ollama['per_request_minor']);
        $this->assertSame('estimated', $ollama['cost_status']);
        $openai = collect($data['by_provider'])->firstWhere('provider', 'openai');
        $this->assertSame('not_configured', $openai['cost_status']);

        // Reported cost (recorded with each call) is never added to the estimate.
        $reported = collect($data['reported'])->keyBy('cost_source');
        $this->assertEquals(0.5, $reported['estimate']['amount']);
        $this->assertSame('USD', $reported['estimate']['currency']);
        $this->assertSame('reported', $reported['estimate']['label']);

        $days = collect($data['by_day'])->keyBy('date');
        $this->assertSame(7000, $days['2026-12-03']['estimated_minor']);
        $this->assertSame(['2026-12-03', '2026-12-07'], $data['thresholds']['days_over']);
        $this->assertSame(23000, $data['by_month'][0]['estimated_minor']);
        $this->assertSame(6, collect($data['by_plan'])->firstWhere('plan', 'pro')['requests']); // paying (5) + sandbox (1), both on "pro"

        $onlyOllama = $this->asAdmin($admin)->getJson(self::URL.'?from=2026-12-01&to=2026-12-10&provider=ollama')->json('data.estimated');
        $this->assertSame(10000, $onlyOllama['total_minor']);

        // Rates listing and the audit trail.
        $rates = $this->asAdmin($admin)->getJson(self::URL.'/rates')->assertOk()->json('data');
        $this->assertCount(3, $rates['prices']);
        $this->assertSame(5000, $rates['settings']['daily_threshold_minor']);
        $this->assertGreaterThanOrEqual(4, AdminAuditLog::query()->where('module', 'ai')->where('action', 'like', 'ai.cost%')->count());

        $uuid = $rates['infrastructure'][0]['uuid'];
        $this->asAdmin($admin)->postJson(self::URL."/infrastructure/{$uuid}/end", ['effective_until' => '2026-11-01'])->assertStatus(422);
        $this->asAdmin($admin)->postJson(self::URL."/infrastructure/{$uuid}/end", ['effective_until' => '2026-12-05', 'reason' => 'Server stopped'])->assertOk();
        $this->assertSame(5000, $this->asAdmin($admin)->getJson(self::URL.'?from=2026-12-01&to=2026-12-10&provider=ollama')->json('data.estimated.total_minor'));
    }

    public function test_rate_writes_need_ai_edit_and_reads_need_analytics_view(): void
    {
        $viewer = $this->adminWith(['analytics.view']);
        $this->asAdmin($viewer)->getJson(self::URL)->assertOk();
        $this->asAdmin($viewer)->postJson(self::URL.'/prices', ['provider' => 'claude', 'input_minor_per_million' => 1, 'output_minor_per_million' => 1, 'effective_from' => '2026-12-01'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'ai.edit');
        $this->asAdmin($viewer)->putJson(self::URL.'/settings', ['daily_threshold_minor' => 1, 'monthly_threshold_minor' => 1])->assertForbidden();

        $aiOnly = $this->adminWith(['ai.edit']);
        $this->asAdmin($aiOnly)->getJson(self::URL)->assertForbidden();
        $this->asAdmin($aiOnly)->postJson(self::URL.'/prices', ['provider' => 'mock', 'input_minor_per_million' => 1, 'output_minor_per_million' => 1, 'effective_from' => '2026-12-01'])->assertStatus(422);

        $client = $this->makeUser(PlatformRole::Client);
        $this->withHeaders($this->bearer($client))->getJson(self::URL)->assertForbidden();
    }
}

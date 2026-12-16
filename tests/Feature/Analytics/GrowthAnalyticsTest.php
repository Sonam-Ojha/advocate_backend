<?php

namespace Tests\Feature\Analytics;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (§19, §20): user growth, engagement, retention cohorts and feature usage on fixture data. */
class GrowthAnalyticsTest extends TestCase
{
    use AdminTestHelpers, AnalyticsTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    /** @var array<string, User> */
    private array $u = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00');
        config(['legalworkspace.analytics.min_group_size' => 3, 'legalworkspace.analytics.cohort_weeks' => 8]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedUsers(): void
    {
        $adv = fn (string $at) => $this->makeUser(PlatformRole::Advocate, ['created_at' => $at]);
        $this->u = [
            'a1' => $adv('2026-11-20 06:00:00'),
            'a2' => $adv('2026-12-02 06:00:00'),
            'a3' => $adv('2026-12-02 07:00:00'),
            'a4' => $adv('2026-12-05 06:00:00'),
            'a5' => $adv('2026-12-10 06:00:00'),
            'c1' => $this->makeUser(PlatformRole::Client, ['created_at' => '2026-12-03 06:00:00']),
            // 20:00 UTC on the 11th is 01:30 on the 12th in Asia/Kolkata.
            'c2' => $this->makeUser(PlatformRole::Client, ['created_at' => '2026-12-11 20:00:00']),
        ];
        $this->makeUser(PlatformRole::SuperAdmin, ['created_at' => '2026-12-04 06:00:00']);
        $this->makeUser(PlatformRole::Advocate, ['created_at' => '2026-12-04 06:00:00'])->delete();

        $this->verification($this->u['a1'], 'verified');
        $this->verification($this->u['a2'], 'verified');
        $this->verification($this->u['a3'], 'pending');
        foreach (['a1', 'a2', 'a3', 'a4'] as $k) {
            $this->stateOf($this->u[$k], 'Maharashtra');
        }
        $this->stateOf($this->u['a5'], 'Goa');
    }

    private function admin(): User
    {
        return $this->adminWith(['analytics.view']);
    }

    public function test_registration_totals_by_day_role_state_and_filters(): void
    {
        $this->seedUsers();
        $admin = $this->admin();
        $data = $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/growth?from=2026-12-01&to=2026-12-12')->assertOk()->json('data');

        $this->assertSame(7, $data['totals']['registered']);
        $this->assertSame(5, $data['totals']['advocates']);
        $this->assertSame(2, $data['totals']['clients']);
        $this->assertSame(2, $data['totals']['verified_advocates']);
        $this->assertSame(6, $data['totals']['new_registrations']);
        $this->assertSame(4, $data['totals']['new_advocates']);
        $this->assertSame(1, $data['totals']['previous_period_registrations']);
        $this->assertEquals(500.0, $data['totals']['growth_rate_percent']);

        $days = collect($data['by_day'])->keyBy('date');
        $this->assertCount(12, $days);
        $this->assertSame(2, $days['2026-12-02']['advocates']);
        $this->assertSame(1, $days['2026-12-03']['clients']);
        $this->assertSame(0, $days['2026-12-11']['total']);
        $this->assertSame(1, $days['2026-12-12']['clients']);
        $this->assertSame(6, $data['by_month'][0]['total']);

        // Small states are merged into "other"; district is reported as unavailable, never invented.
        $this->assertSame([['state' => 'Maharashtra', 'key' => 'maharashtra', 'advocates' => 4, 'new_in_range' => 3, 'merged_groups' => null],
            ['state' => null, 'key' => 'other', 'advocates' => 1, 'new_in_range' => null, 'merged_groups' => 1]], $data['by_state']['items']);
        $this->assertSame('unavailable', $data['by_district']['status']);

        $get = fn (string $q) => $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/growth?'.$q)->assertOk()->json('data.totals');
        $this->assertSame(2, $get('from=2026-12-04&to=2026-12-10')['new_registrations']);
        $this->assertSame(2, $get('from=2026-12-01&to=2026-12-12&role=client')['registered']);
        $this->assertSame(4, $get('from=2026-12-01&to=2026-12-12&state=Maharashtra')['registered']);
        $this->assertSame(2, $get('from=2026-12-01&to=2026-12-12&verification=verified')['registered']);
        $this->assertSame(7, $get('from=2026-12-01&to=2026-12-12&district=Pune')['registered']); // accepted, not applied

        $plan = $this->billingPlan(['code' => 'pro-monthly']);
        $this->subscribe($this->u['a2'], $plan);
        $this->assertSame(1, $get('from=2026-12-01&to=2026-12-12&plan=pro-monthly')['registered']);

        $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/growth?from=2026-12-10&to=2026-12-01')->assertStatus(422);
        $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/growth?from=2024-01-01&to=2026-12-01')->assertStatus(422);
        $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/growth?role=super_admin')->assertStatus(422);
    }

    public function test_conversion_counts_activation_and_real_payments_only(): void
    {
        $this->seedUsers();
        $this->activity($this->u['a2'], '2026-12-08');
        $this->activity($this->u['a3'], '2026-12-02'); // registration day only: not activated
        $this->activity($this->u['c1'], '2026-12-11');
        $plan = $this->billingPlan();
        $this->paymentRow($this->u['a2'], $plan, 99900, 'razorpay', '2026-12-03 10:00:00');
        $this->paymentRow($this->u['a3'], $plan, 99900, 'mock', '2026-12-03 10:00:00');

        $c = $this->asAdmin($this->admin())->getJson('/api/v1/admin/analytics/growth?from=2026-12-01&to=2026-12-12')->assertOk()->json('data.conversion');
        $this->assertSame(['registered' => 6, 'activated' => 2, 'activation_rate_percent' => 33.3, 'advocates_registered' => 4,
            'advocates_paid' => 1, 'paid_conversion_rate_percent' => 25], $c);
    }

    public function test_dau_wau_mau_returning_users_platforms_onboarding_and_cohorts(): void
    {
        $this->seedUsers();
        $this->activity($this->u['a1'], '2026-11-25');
        $this->activity($this->u['a1'], '2026-12-12');
        $this->activity($this->u['a2'], '2026-12-02');
        $this->activity($this->u['a2'], '2026-12-08');
        $this->activity($this->u['a2'], '2026-12-12');
        $this->activity($this->u['a3'], '2026-12-02');
        $this->activity($this->u['c1'], '2026-12-11');
        $this->activity($this->u['c1'], '2026-12-11', 'android');
        UserPreference::query()->create(['user_id' => $this->u['a2']->id, 'onboarding' => ['completed_at' => now()->toIso8601String()]]);
        UserPreference::query()->create(['user_id' => $this->u['a3']->id, 'onboarding' => ['dismissed_at' => now()->toIso8601String(), 'completed_at' => null]]);

        $data = $this->asAdmin($this->admin())->getJson('/api/v1/admin/analytics/engagement?from=2026-12-01&to=2026-12-12')->assertOk()->json('data');
        $this->assertSame(4, $data['active_users']);
        $this->assertSame(2, $data['dau']);
        $this->assertSame(3, $data['wau']);
        $this->assertSame(4, $data['mau']);
        $this->assertSame(1, $data['returning_users']);
        $this->assertSame(3, $data['new_active_users']);
        $platforms = collect($data['by_platform'])->pluck('active_users', 'platform')->all();
        $this->assertSame(['web' => 4, 'android' => 1, 'ios' => 0, 'api' => 0], $platforms);
        $this->assertSame(2, collect($data['by_day'])->firstWhere('date', '2026-12-02')['active_users']);
        $this->assertSame(['registered' => 6, 'completed' => 1, 'dismissed' => 1, 'completion_rate_percent' => 16.7], $data['onboarding']);

        $cohorts = collect($data['retention']['cohorts'])->keyBy('week_start');
        $this->assertCount(8, $cohorts);
        $week = $cohorts['2026-11-30'];
        $this->assertSame(4, $week['users']);
        $this->assertSame([['week' => 0, 'active_users' => 2, 'percent' => 50], ['week' => 1, 'active_users' => 2, 'percent' => 50]], $week['weeks']);
        $this->assertTrue($cohorts['2026-12-07']['suppressed']); // 2 users < 3
        $this->assertNull($cohorts['2026-12-07']['users']);

        // Role filter on the activity figures.
        $clients = $this->asAdmin($this->admin())->getJson('/api/v1/admin/analytics/engagement?from=2026-12-01&to=2026-12-12&role=client')->json('data');
        $this->assertSame(1, $clients['active_users']);
        $this->assertSame(0, $clients['dau']);
    }

    public function test_feature_usage_adoption_ranking_and_plan_breakdown(): void
    {
        $this->seedUsers();
        $plan = $this->billingPlan(['code' => 'pro']);
        foreach (['a1', 'a2', 'a3', 'c1'] as $k) {
            $this->activity($this->u[$k], '2026-12-10');
        }
        $row = fn (string $date, string $feature, string $k, string $role, int $events, string $planCode = '') => DB::table('feature_usage_users')->insert([
            'date' => $date, 'feature' => $feature, 'user_id' => $this->u[$k]->id, 'role' => $role, 'plan_code' => $planCode, 'events' => $events,
        ]);
        $row('2026-12-10', 'cases', 'a1', 'advocate', 5, 'pro');
        $row('2026-12-10', 'cases', 'a2', 'advocate', 3, 'pro');
        $row('2026-12-11', 'cases', 'a2', 'advocate', 2, 'pro');
        $row('2026-12-10', 'chat', 'c1', 'client', 4);
        $row('2026-12-10', 'ai_assistant', 'a3', 'advocate', 1, 'pro');
        $daily = fn (string $date, string $feature, string $role, int $events, int $users, string $planCode = '') => DB::table('feature_usage_daily')->insert([
            'date' => $date, 'feature' => $feature, 'role' => $role, 'plan_code' => $planCode, 'events' => $events, 'users' => $users,
        ]);
        $daily('2026-12-10', 'cases', 'advocate', 8, 2, 'pro');
        $daily('2026-12-11', 'cases', 'advocate', 2, 1, 'pro');
        $daily('2026-12-10', 'chat', 'client', 4, 1);
        $daily('2026-12-10', 'ai_assistant', 'advocate', 1, 1, 'pro');

        $data = $this->asAdmin($this->admin())->getJson('/api/v1/admin/analytics/features?from=2026-12-01&to=2026-12-12')->assertOk()->json('data');
        $f = collect($data['features'])->keyBy('feature');
        $this->assertCount(14, $f);
        $this->assertSame(10, $f['cases']['events']);
        $this->assertSame(3, $f['cases']['user_days']);
        $this->assertSame(2, $f['cases']['users']);
        $this->assertSame(4, $data['active_users']);
        $this->assertEquals(50.0, $f['cases']['adoption_percent']);
        $this->assertSame(0, $f['search']['users']);
        $this->assertSame('cases', $data['most_used'][0]);
        $this->assertContains('search', $data['least_used']);
        $this->assertSame(13, collect($data['by_day'])->firstWhere('date', '2026-12-10')['events']); // 8 cases + 4 chat + 1 AI
        $this->assertSame([['plan' => 'pro', 'users' => 3, 'events' => 11], ['plan' => 'other', 'users' => 1, 'events' => 4]], $data['by_plan']); // no plan: 1 user < 3, merged
        $this->assertEquals(1.0, $data['engagement']['features_per_user']);

        $advocates = $this->asAdmin($this->admin())->getJson('/api/v1/admin/analytics/features?from=2026-12-01&to=2026-12-12&role=advocate&plan=pro')->json('data');
        $this->assertSame(0, collect($advocates['features'])->firstWhere('feature', 'chat')['events']);
        $this->asAdmin($this->admin())->getJson('/api/v1/admin/analytics/features?feature=nonsense')->assertStatus(422);
    }

    public function test_permissions_are_required(): void
    {
        $other = $this->adminWith(['expenses.view']);
        $this->asAdmin($other)->getJson('/api/v1/admin/analytics/growth')->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->asAdmin($other)->getJson('/api/v1/admin/analytics/engagement')->assertForbidden();
        $this->asAdmin($other)->getJson('/api/v1/admin/analytics/features')->assertForbidden();

        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/analytics/growth')->assertForbidden();

        // The export needs its own permission and a fresh password.
        $viewer = $this->adminWith(['analytics.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/analytics/export?report=growth')->assertForbidden();
        $exporter = $this->adminWith(['analytics.view', 'analytics.export']);
        $this->asAdmin($exporter, reauth: false)->getJson('/api/v1/admin/analytics/export?report=growth')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->seedUsers();
        $csv = $this->asAdmin($exporter)->get('/api/v1/admin/analytics/export?report=growth&from=2026-12-01&to=2026-12-12')->assertOk()->streamedContent();
        $this->assertStringStartsWith('date,advocates,clients,total', $csv);
        $this->assertStringContainsString('2026-12-02,2,0,2', $csv);
        foreach (['engagement', 'features', 'ai_cost', 'profitability'] as $report) {
            $this->asAdmin($exporter)->get("/api/v1/admin/analytics/export?report={$report}")->assertOk();
        }
    }
}

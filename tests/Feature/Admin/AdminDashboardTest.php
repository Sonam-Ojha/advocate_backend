<?php

namespace Tests\Feature\Admin;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16: the Super Admin dashboard counts real rows, follows the date range and shows only permitted sections. */
class AdminDashboardTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        config(['legalworkspace.admin.timezone' => 'Asia/Kolkata']);
    }

    public function test_the_owner_sees_real_counts_for_the_range(): void
    {
        Carbon::setTestNow('2026-12-12 06:00:00');
        $this->makeUser(PlatformRole::Advocate);
        $old = $this->makeUser(PlatformRole::Advocate);
        $old->forceFill(['created_at' => now()->subDays(60)])->save();
        $suspended = $this->makeUser(PlatformRole::Advocate);
        $suspended->forceFill(['status' => UserStatus::Suspended])->save();
        $this->makeUser(PlatformRole::Client);
        $owner = $this->ownerAdmin();

        $response = $this->asAdmin($owner)->getJson('/api/v1/admin/dashboard?from=2026-12-01&to=2026-12-12')->assertOk()
            ->assertJsonPath('data.range.from', '2026-12-01')
            ->assertJsonPath('data.range.to', '2026-12-12')
            ->assertJsonPath('data.sections.people.advocate.total', 3)
            ->assertJsonPath('data.sections.people.advocate.active', 2)
            ->assertJsonPath('data.sections.people.advocate.suspended', 1)
            ->assertJsonPath('data.sections.people.advocate.new_in_range', 2)
            ->assertJsonPath('data.sections.people.client.total', 1);

        $series = collect($response->json('data.sections.people.registrations.advocate'));
        $this->assertCount(12, $series);
        $this->assertSame(2, $series->firstWhere('date', '2026-12-12')['value']);
        $this->assertCount(12, $response->json('data.sections.people.sign_ins'));
        $this->assertCount(12, $response->json('data.sections.usage.cases.series'));
        $this->assertCount(12, $response->json('data.sections.billing.revenue'));
        $this->assertCount(12, $response->json('data.sections.ai.series.cost_usd'));
        foreach (['locations', 'usage', 'verification', 'support', 'billing', 'ai'] as $section) {
            $this->assertNotNull($response->json("data.sections.$section"), $section);
        }
    }

    public function test_the_charts_count_per_platform_day(): void
    {
        Carbon::setTestNow('2026-12-12 06:00:00');
        $advocate = $this->practiceOwner();
        $this->caseOf($advocate);
        // 20:00 UTC on 11 Dec is 01:30 on 12 Dec in Asia/Kolkata; the same person twice that day counts once.
        foreach (['2026-12-11 20:00:00', '2026-12-12 04:00:00', '2026-12-10 08:00:00'] as $at) {
            DB::table('auth_events')->insert(['uuid' => (string) Str::uuid(), 'type' => 'login_succeeded', 'user_id' => $advocate->id, 'occurred_at' => $at, 'created_at' => $at]);
        }
        $this->subscribe($advocate, $this->billingPlan(['name' => 'Gold']));

        $data = $this->asAdmin($this->ownerAdmin())->getJson('/api/v1/admin/dashboard?from=2026-12-10&to=2026-12-12')->assertOk()->json('data.sections');
        $this->assertSame([1, 0, 1], array_column($data['people']['sign_ins'], 'value'));
        $this->assertSame(1, $data['usage']['cases']['in_range']);
        $this->assertSame(1, collect($data['usage']['cases']['series'])->firstWhere('date', '2026-12-12')['value']);
        $this->assertSame([['name' => 'Gold', 'count' => 1]], $data['billing']['plans']);
    }

    public function test_sections_follow_the_admin_role_and_the_page_needs_dashboard_view(): void
    {
        $support = $this->adminWith(['dashboard.view', 'support.view']);
        $sections = $this->asAdmin($support)->getJson('/api/v1/admin/dashboard')->assertOk()->json('data.sections');
        $this->assertSame(['support'], array_keys($sections));

        $none = $this->adminWith(['audit.view']);
        $this->asAdmin($none)->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('code', 'permission_denied');
    }

    public function test_the_range_is_validated_and_capped(): void
    {
        $owner = $this->ownerAdmin();
        $this->asAdmin($owner)->getJson('/api/v1/admin/dashboard?from=2026-12-10&to=2026-12-01')->assertUnprocessable();
        $this->asAdmin($owner)->getJson('/api/v1/admin/dashboard?from=2020-01-01&to=2026-12-12')->assertOk()
            ->assertJsonPath('data.range.from', '2025-12-12');
    }

    public function test_an_advocate_token_cannot_read_the_dashboard(): void
    {
        $advocate = $this->makeUser(PlatformRole::Advocate);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/dashboard')->assertForbidden();
    }
}

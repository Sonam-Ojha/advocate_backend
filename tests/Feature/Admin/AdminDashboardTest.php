<?php

namespace Tests\Feature\Admin;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16: the Super Admin dashboard counts real rows, follows the date range and shows only permitted sections. */
class AdminDashboardTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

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
        $this->assertSame(2, $series->firstWhere('date', '2026-12-12')['count']);
        foreach (['locations', 'verification', 'deletion', 'support', 'feedback', 'moderation', 'billing', 'ai'] as $section) {
            $this->assertNotNull($response->json("data.sections.$section"), $section);
        }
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

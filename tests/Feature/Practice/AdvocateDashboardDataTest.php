<?php

namespace Tests\Feature\Practice;

use App\Enums\PlatformRole;
use App\Models\AdvocateStatistic;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class AdvocateDashboardDataTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_dashboard_counts_come_from_the_advocates_own_records(): void
    {
        $this->travelTo(now('Asia/Kolkata')->setDate(2026, 12, 8)->setTime(10, 0));
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate, ['name' => 'Ravi Kumar']);
        $portal = $this->clientOf($advocate, ['name' => 'Meena Joshi']);
        $portal->forceFill(['user_id' => $this->makeUser(PlatformRole::Client)->id])->save();
        $this->clientOf($advocate, ['name' => 'Gone'])->forceFill(['archived_at' => now()])->save();

        $this->caseOf($advocate, [$client], ['title' => 'Today case', 'status' => 'active', 'next_hearing_date' => '2026-12-08']);
        $this->caseOf($advocate, [$client], ['title' => 'Next week', 'status' => 'pending', 'next_hearing_date' => '2026-12-12']);
        $this->caseOf($advocate, [$portal], ['title' => 'Overdue', 'status' => 'active', 'next_hearing_date' => '2026-12-01']);
        $this->caseOf($advocate, [$portal], ['title' => 'Closed', 'status' => 'closed', 'next_hearing_date' => '2026-12-09']);
        $this->caseOf($advocate, [$client], ['title' => 'Archived', 'status' => 'active'])->forceFill(['archived_at' => now()])->save();

        // Another practice's records never count.
        $other = $this->practiceOwner();
        $this->caseOf($other, [$this->clientOf($other)], ['next_hearing_date' => '2026-12-08']);

        $widgets = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets');

        $this->assertSame([4, 2, 1, 1], [
            $widgets['cases']['data']['total'], $widgets['cases']['data']['active'],
            $widgets['cases']['data']['pending'], $widgets['cases']['data']['closed'],
        ]);
        $this->assertCount(4, $widgets['cases']['data']['recent']);
        $this->assertSame(1, $widgets['hearings']['data']['today']);
        $this->assertSame(2, $widgets['hearings']['data']['this_week']);
        $this->assertSame(1, $widgets['hearings']['data']['overdue']);
        $this->assertSame(['Today case', 'Next week'], array_column($widgets['hearings']['data']['items'], 'title'));
        $this->assertSame(2, $widgets['clients']['data']['total']);
        $this->assertSame(1, $widgets['clients']['data']['with_portal']);
        $this->assertEqualsCanonicalizing(['Ravi Kumar', 'Meena Joshi'], array_column($widgets['clients']['data']['recent'], 'name'));
    }

    public function test_dashboard_charts_count_records_per_day(): void
    {
        $this->travelTo(now('Asia/Kolkata')->setDate(2026, 12, 8)->setTime(10, 0));
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $this->caseOf($advocate, [$client], ['title' => 'Today', 'status' => 'active', 'next_hearing_date' => '2026-12-08']);
        $this->caseOf($advocate, [$client], ['title' => 'Friday', 'status' => 'pending', 'next_hearing_date' => '2026-12-12']);
        $this->caseOf($advocate, [$client], ['title' => 'Closed', 'status' => 'closed', 'next_hearing_date' => '2026-12-09']);
        // 7 Dec 23:30 IST is 7 Dec 18:00 UTC: counted on the 7th of the practice's calendar.
        $this->caseOf($advocate, [$client], ['title' => 'Old'])->forceFill(['created_at' => '2026-12-07 18:00:00'])->save();
        // Outside the 30-day window.
        $this->caseOf($advocate, [$client], ['title' => 'Older'])->forceFill(['created_at' => '2026-10-01 10:00:00'])->save();

        $widgets = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets');

        $trend = $widgets['cases']['data']['trend'];
        $this->assertCount(30, $trend);
        $this->assertSame(['date' => '2026-11-09', 'value' => 0], $trend[0]);
        $this->assertSame(['date' => '2026-12-07', 'value' => 1], $trend[28]);
        $this->assertSame(['date' => '2026-12-08', 'value' => 3], $trend[29]);
        $this->assertSame(1, $widgets['clients']['data']['trend'][29]['value']);
        $this->assertCount(30, $widgets['documents']['data']['trend']);

        $ahead = $widgets['hearings']['data']['ahead'];
        $this->assertCount(14, $ahead);
        $this->assertSame(['date' => '2026-12-08', 'value' => 1], $ahead[0]);
        $this->assertSame(0, $ahead[1]['value']);
        $this->assertSame(['date' => '2026-12-12', 'value' => 1], $ahead[4]);
        $this->assertSame(0, $widgets['tasks']['data']['no_due_date']);
    }

    public function test_refresh_command_rebuilds_advocate_statistics(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $this->caseOf($advocate, [$client], ['status' => 'active']);
        $this->caseOf($advocate, [$client], ['status' => 'closed']);
        $idle = $this->makeUser(PlatformRole::Advocate);

        $this->artisan('legalworkspace:refresh-advocate-statistics')->assertSuccessful();

        $row = AdvocateStatistic::where('advocate_id', $advocate->id)->firstOrFail();
        $this->assertSame([2, 1, 0, 1, 0, 1, 0], [
            $row->cases_total, $row->cases_active, $row->cases_pending, $row->cases_closed,
            $row->cases_archived, $row->clients_total, $row->clients_archived,
        ]);
        $this->assertNotNull($row->refreshed_at);
        $this->assertSame(0, AdvocateStatistic::where('advocate_id', $idle->id)->value('cases_total'));
    }
}

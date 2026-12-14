<?php

namespace Tests\Feature\Courts;

use App\Models\Courtroom;
use App\Models\CourtroomUpdate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\CourtTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 12: the Super Admin court console — figures, settings, the directory, reporters and moderation. */
class CourtAdminTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, CourtTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow('2026-12-08 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_overview_gives_counts_only_and_never_practice_data(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $room = $this->courtroom();
        $case = $this->caseOf($advocate, [], ['title' => 'Confidential Matter Title', 'cnr_number' => 'DLHC010012342024']);
        $this->listCase($case, $room, 9);
        $this->withHeaders($this->bearer($advocate))->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'Pending'])->assertOk();
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'item_number' => 3])->assertCreated();

        $response = $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/courts/overview')->assertOk()
            ->assertJsonPath('data.feature_enabled', true)
            ->assertJsonPath('data.today', '2026-12-08')
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.directory', ['courts' => 1, 'courtrooms' => 1, 'inactive_courts' => 0])
            ->assertJsonPath('data.board.reports_today', 1)
            ->assertJsonPath('data.board.rooms_today', 1)
            ->assertJsonPath('data.board.reporters_today', 1)
            ->assertJsonPath('data.tracking', ['cases_with_court_record' => 1, 'cause_list_entries_today' => 1])
            ->assertJsonPath('data.provider_requests_30_days', ['succeeded' => 0, 'failed' => 0]);

        foreach ([$response->getContent(), $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/courts/updates')->assertOk()->getContent()] as $body) {
            $this->assertStringNotContainsString('Confidential Matter Title', $body);
            $this->assertStringNotContainsString('DLHC010012342024', $body);
            $this->assertStringNotContainsString($case->uuid, $body);
        }
    }

    public function test_settings_fall_back_to_config_and_are_validated(): void
    {
        $admin = $this->superAdmin();
        $headers = $this->bearer($admin);

        $this->withHeaders($headers)->getJson('/api/v1/admin/courts/settings')->assertOk()
            ->assertJsonPath('data.saved', false)
            ->assertJsonPath('data.reporting_mode', 'all')
            ->assertJsonPath('data.approaching_items', 5)
            ->assertJsonPath('data.stale_minutes', 30);

        $this->withHeaders($headers)->patchJson('/api/v1/admin/courts/settings', ['approaching_items' => 0, 'stale_minutes' => 2, 'reporting_mode' => 'nobody'])
            ->assertStatus(422)->assertJsonValidationErrors(['approaching_items', 'stale_minutes', 'reporting_mode']);

        $this->withHeaders($headers)->patchJson('/api/v1/admin/courts/settings', ['approaching_items' => 8, 'stale_minutes' => 45])->assertOk()
            ->assertJsonPath('data.saved', true)->assertJsonPath('data.approaching_items', 8)->assertJsonPath('data.stale_minutes', 45)
            ->assertJsonPath('data.reporting_mode', 'all');

        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts/status')->assertOk()
            ->assertJsonPath('data.approaching_items', 8)->assertJsonPath('data.stale_minutes', 45);
    }

    public function test_the_admin_tidies_the_directory_and_inactive_courts_leave_the_advocate_lists(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($admin);

        $court = $this->withHeaders($headers)->postJson('/api/v1/admin/courts/directory', ['name' => 'Dist Court Pune', 'type' => 'district_court', 'city' => 'Pune'])
            ->assertCreated()->json('data.uuid');
        $room = $this->withHeaders($headers)->postJson("/api/v1/admin/courts/directory/{$court}/courtrooms", ['name' => 'Court Hall 3'])
            ->assertCreated()->assertJsonCount(1, 'data.courtrooms')->json('data.courtrooms.0.uuid');
        $other = $this->court('Bombay High Court', 'Mumbai');

        $this->withHeaders($headers)->patchJson("/api/v1/admin/courts/directory/{$court}", ['name' => 'District and Sessions Court, Pune', 'state' => 'Maharashtra'])
            ->assertOk()->assertJsonPath('data.name', 'District and Sessions Court, Pune')->assertJsonPath('data.state', 'Maharashtra')
            ->assertJsonPath('data.type', 'district_court')->assertJsonPath('data.city', 'Pune');
        // Renaming onto an existing court is refused.
        $this->withHeaders($headers)->patchJson("/api/v1/admin/courts/directory/{$court}", ['name' => 'Bombay High Court', 'city' => 'Mumbai'])
            ->assertStatus(409)->assertJsonPath('code', 'court_exists');

        $this->withHeaders($headers)->patchJson("/api/v1/admin/courts/courtrooms/{$room}", ['judge_name' => 'Smt. R. Deshpande', 'is_active' => false])
            ->assertOk()->assertJsonPath('data.courtrooms.0.is_active', false)->assertJsonPath('data.courtrooms.0.judge_name', 'Smt. R. Deshpande');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts?q=Pune')->assertOk()->assertJsonPath('data.items.0.courtrooms', []);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/courts/board/{$room}")->assertNotFound();
        $this->reportRoom($advocate, Courtroom::query()->where('uuid', $room)->firstOrFail(), ['status' => 'risen'])->assertNotFound();

        $this->withHeaders($this->bearer($admin))->patchJson("/api/v1/admin/courts/directory/{$other->uuid}", ['is_active' => false])->assertOk()
            ->assertJsonPath('data.is_active', false);
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts?q=Bombay')->assertOk()->assertJsonPath('data.items', []);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/courts', ['name' => 'Bombay High Court', 'type' => 'high_court', 'city' => 'Mumbai'])
            ->assertStatus(409)->assertJsonPath('code', 'court_inactive');
        // The admin still sees everything.
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/courts/directory')->assertOk()->assertJsonCount(2, 'data.items');
    }

    public function test_reporters_are_listed_with_their_reports_and_a_wrong_report_can_be_removed(): void
    {
        $admin = $this->superAdmin();
        $busy = $this->practiceOwner(['name' => 'Aarti Busy']);
        $quiet = $this->practiceOwner(['name' => 'Bharat Quiet']);
        $room = $this->courtroom();
        $this->reportRoom($busy, $room, ['status' => 'in_progress', 'item_number' => 4])->assertCreated();
        Carbon::setTestNow(now()->addMinutes(3));
        $this->reportRoom($busy, $room, ['status' => 'in_progress', 'item_number' => 44])->assertCreated();
        $headers = $this->bearer($admin);

        $this->withHeaders($headers)->getJson('/api/v1/admin/courts/reporters')->assertOk()
            ->assertJsonPath('data.reporting_mode', 'all')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.name', 'Aarti Busy')
            ->assertJsonPath('data.items.0.reports', 2)
            ->assertJsonPath('data.items.0.state', 'allowed')
            ->assertJsonPath('data.items.0.decision', null)
            ->assertJsonPath('data.items.1.reports', 0);

        $this->withHeaders($headers)->putJson("/api/v1/admin/courts/reporters/{$quiet->uuid}", ['status' => 'approved'])->assertOk();
        $this->withHeaders($headers)->getJson('/api/v1/admin/courts/reporters?status=approved')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.name', 'Bharat Quiet');
        $this->withHeaders($headers)->getJson('/api/v1/admin/courts/reporters?status=undecided&search=aarti')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.name', 'Aarti Busy');
        // Only advocates can be reporters.
        $this->withHeaders($headers)->putJson("/api/v1/admin/courts/reporters/{$admin->uuid}", ['status' => 'approved'])->assertNotFound();

        // Removing the wrong report puts the room back to the one before it.
        $wrong = $this->withHeaders($headers)->getJson('/api/v1/admin/courts/updates')->assertOk()
            ->assertJsonPath('data.items.0.item_number', 44)
            ->assertJsonPath('data.items.0.reported_by.name', 'Aarti Busy')
            ->assertJsonPath('data.items.0.courtroom.court.name', 'Delhi High Court')
            ->json('data.items.0.uuid');
        $this->withHeaders($headers)->deleteJson("/api/v1/admin/courts/updates/{$wrong}")->assertOk();
        $this->withHeaders($this->bearer($quiet))->getJson("/api/v1/courts/board/{$room->uuid}")->assertOk()
            ->assertJsonPath('data.room.current.item_number', 4);
        $this->assertSame(1, CourtroomUpdate::query()->count());
    }

    public function test_court_messages_exist_in_hindi_with_the_same_keys(): void
    {
        $keys = function (array $lines, string $prefix = '') use (&$keys): array {
            $all = [];
            foreach ($lines as $key => $value) {
                $all = [...$all, ...(is_array($value) ? $keys($value, "{$prefix}{$key}.") : ["{$prefix}{$key}"])];
            }
            sort($all);

            return $all;
        };

        $this->assertTrue(File::exists(lang_path('hi/courts.php')));
        $this->assertSame($keys(require lang_path('en/courts.php')), $keys(require lang_path('hi/courts.php')));
        $this->assertSame(
            $keys((require lang_path('en/notifications.php'))['court']),
            $keys((require lang_path('hi/notifications.php'))['court']),
        );
        $this->assertNotSame(__('courts.report_saved', [], 'en'), __('courts.report_saved', [], 'hi'));
    }
}

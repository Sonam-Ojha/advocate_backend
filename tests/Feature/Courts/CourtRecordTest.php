<?php

namespace Tests\Feature\Courts;

use App\Enums\CaseActivityType;
use App\Enums\MembershipRole;
use App\Models\CaseActivity;
use App\Models\CourtCaseEntry;
use App\Models\CourtCaseTracking;
use App\Models\CourtRequest;
use App\Models\Hearing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\CourtTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 12: the court record of a case — manual entry, CNR refresh from a provider, sources, scope and permissions. */
class CourtRecordTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, CourtTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const CNR = 'DLHC010012342024';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_new_case_has_an_empty_court_record_and_no_provider(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['cnr_number' => self::CNR]);

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}/court")->assertOk()
            ->assertJsonPath('data.case.cnr_number', self::CNR)
            ->assertJsonPath('data.tracking', null)
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.can_refresh', false)
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.hearings', [])
            ->assertJsonPath('data.orders', [])
            ->assertJsonPath('data.cause_list', []);
    }

    public function test_the_advocate_records_the_court_status_by_hand_and_it_is_marked_manual(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);

        $this->withHeaders($this->bearer($advocate))->putJson("/api/v1/cases/{$case->uuid}/court", [
            'court_status' => '  Pending  ',
            'stage' => 'Arguments',
            'registration_number' => 'CS/123/2024',
            'next_hearing_date' => '2026-12-20',
        ])->assertOk()
            ->assertJsonPath('data.tracking.court_status', 'Pending')
            ->assertJsonPath('data.tracking.stage', 'Arguments')
            ->assertJsonPath('data.tracking.next_hearing_date', '2026-12-20')
            ->assertJsonPath('data.tracking.source', 'manual')
            ->assertJsonPath('data.tracking.provider', null)
            ->assertJsonPath('data.tracking.synced_at', null)
            ->assertJsonPath('data.tracking.updated_by.uuid', $advocate->uuid)
            // The court's next date is not in the diary: the court record never schedules a hearing by itself.
            ->assertJsonPath('data.next_date_in_diary', false);

        $this->assertSame(0, Hearing::query()->where('case_id', $case->id)->count());
        $this->assertNull($case->fresh()->next_hearing_date);

        $activity = CaseActivity::query()->where('case_id', $case->id)->where('type', CaseActivityType::CourtRecordUpdated->value)->sole();
        $this->assertFalse($activity->client_visible);
        $this->assertSame(['source' => 'manual', 'what' => 'status'], $activity->properties);

        // Once the hearing is in the diary the hint goes away.
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}/court")
            ->assertJsonPath('data.next_date_in_diary', true);
    }

    public function test_hearing_history_and_orders_are_added_changed_and_deleted_by_hand(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/entries", [
            'kind' => 'hearing', 'entry_date' => '2026-11-10', 'title' => 'Framing of issues', 'details' => 'Issues framed.', 'next_date' => '2026-12-20',
            'order_url' => 'https://example.test/ignored-for-a-hearing.pdf',
        ])->assertCreated()
            ->assertJsonPath('data.hearings.0.title', 'Framing of issues')
            ->assertJsonPath('data.hearings.0.next_date', '2026-12-20')
            ->assertJsonPath('data.hearings.0.order_url', null)
            ->assertJsonPath('data.hearings.0.source', 'manual')
            ->assertJsonPath('data.hearings.0.editable', true);

        $order = $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/entries", [
            'kind' => 'order', 'entry_date' => '2026-11-10', 'title' => 'Interim order', 'order_url' => 'https://example.test/orders/1.pdf', 'next_date' => '2026-12-20',
        ])->assertCreated()
            ->assertJsonPath('data.orders.0.order_url', 'https://example.test/orders/1.pdf')
            ->assertJsonPath('data.orders.0.next_date', null)
            ->json('data.orders.0.uuid');

        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}/court/entries/{$order}", ['title' => 'Interim stay granted'])
            ->assertOk()
            ->assertJsonPath('data.orders.0.title', 'Interim stay granted')
            ->assertJsonPath('data.orders.0.entry_date', '2026-11-10')
            ->assertJsonPath('data.orders.0.order_url', 'https://example.test/orders/1.pdf');

        // Order links are https only; the kind cannot be changed afterwards.
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}/court/entries/{$order}", ['order_url' => 'http://example.test/o.pdf'])
            ->assertStatus(422)->assertJsonValidationErrors('order_url');
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}/court/entries/{$order}", ['kind' => 'hearing'])
            ->assertStatus(422)->assertJsonValidationErrors('kind');

        $this->withHeaders($headers)->deleteJson("/api/v1/cases/{$case->uuid}/court/entries/{$order}")->assertOk()
            ->assertJsonPath('data.orders', [])
            ->assertJsonCount(1, 'data.hearings');
    }

    public function test_refresh_is_refused_without_a_provider_or_without_a_cnr(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['cnr_number' => self::CNR]);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/refresh")
            ->assertStatus(409)->assertJsonPath('code', 'court_provider_unavailable');

        $this->enableCourtProvider();
        $noCnr = $this->caseOf($advocate);
        $this->withHeaders($headers)->getJson("/api/v1/cases/{$noCnr->uuid}/court")
            ->assertJsonPath('data.provider.key', 'mock')->assertJsonPath('data.can_refresh', false);
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$noCnr->uuid}/court/refresh")
            ->assertStatus(422)->assertJsonPath('code', 'court_cnr_required');

        $this->assertSame(0, CourtCaseTracking::query()->count());
        $this->assertSame(0, CourtRequest::query()->count());
    }

    public function test_sandbox_refresh_fills_the_record_marks_it_sandbox_and_keeps_what_was_typed_by_hand(): void
    {
        $this->enableCourtProvider();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['cnr_number' => self::CNR]);
        $headers = $this->bearer($advocate);

        $manual = $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/entries", [
            'kind' => 'hearing', 'entry_date' => '2026-12-01', 'title' => 'Typed by hand',
        ])->assertCreated()->json('data.hearings.0.uuid');

        $data = $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/refresh")->assertOk()
            ->assertJsonPath('data.tracking.source', 'sandbox')
            ->assertJsonPath('data.tracking.provider', 'mock')
            ->assertJsonPath('data.tracking.provider_label', 'Development sandbox')
            ->assertJsonPath('data.tracking.last_sync_error', null)
            ->assertJsonCount(3, 'data.hearings')
            ->assertJsonCount(1, 'data.orders')
            ->json('data');
        $this->assertNotNull($data['tracking']['synced_at']);

        $bySource = collect($data['hearings'])->groupBy('source')->map->count()->all();
        $this->assertSame(['manual' => 1, 'sandbox' => 2], $bySource);
        $sandbox = collect($data['hearings'])->firstWhere('title', 'Appearance (sandbox)');
        $this->assertFalse($sandbox['editable']);

        // A provider entry cannot be changed or deleted by hand.
        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$case->uuid}/court/entries/{$sandbox['uuid']}", ['title' => 'Changed'])
            ->assertStatus(409)->assertJsonPath('code', 'court_entry_not_editable');
        $this->withHeaders($headers)->deleteJson("/api/v1/cases/{$case->uuid}/court/entries/{$sandbox['uuid']}")
            ->assertStatus(409);

        // The diary is untouched, and the call was logged without the CNR.
        $this->assertSame(0, Hearing::query()->where('case_id', $case->id)->count());
        $request = CourtRequest::query()->sole();
        $this->assertSame(['mock', 'case_status', 'succeeded'], [$request->provider, $request->purpose, $request->status]);
        $this->assertStringNotContainsString(self::CNR, json_encode($request->getAttributes()));

        // Too soon: refused. Later: the provider's entries are updated in place, never duplicated.
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/refresh")
            ->assertStatus(429)->assertJsonPath('code', 'court_refresh_too_soon');
        Carbon::setTestNow(now()->addMinutes(5));
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/court/refresh")->assertOk()
            ->assertJsonCount(3, 'data.hearings');
        $this->assertSame(4, CourtCaseEntry::query()->where('case_id', $case->id)->count());
        $this->assertTrue(CourtCaseEntry::query()->where('uuid', $manual)->exists());
        $this->assertSame($sandbox['uuid'], CourtCaseEntry::query()->where('case_id', $case->id)->where('external_ref', 'h1')->value('uuid'));
    }

    public function test_a_failed_refresh_changes_nothing_and_returns_the_provider_error_code(): void
    {
        $this->enableCourtProvider();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['cnr_number' => 'DLHC010012340000']);
        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'Pending'])->assertOk();

        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/court/refresh")
            ->assertStatus(502)
            ->assertJsonPath('code', 'court_refresh_failed')
            ->assertJsonPath('meta.provider_error', 'case_not_found');

        $this->withHeaders($headers)->getJson("/api/v1/cases/{$case->uuid}/court")
            ->assertJsonPath('data.tracking.court_status', 'Pending')
            ->assertJsonPath('data.tracking.source', 'manual')
            ->assertJsonPath('data.tracking.last_sync_error', 'case_not_found');
        $this->assertSame('failed', CourtRequest::query()->sole()->status);
    }

    public function test_the_sandbox_provider_is_not_used_in_production(): void
    {
        $this->enableCourtProvider();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['cnr_number' => self::CNR]);

        $this->app->detectEnvironment(fn () => 'production');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}/court")->assertOk()
            ->assertJsonPath('data.provider', null);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/court/refresh")
            ->assertStatus(409)->assertJsonPath('code', 'court_provider_unavailable');
    }

    public function test_the_court_record_follows_the_case_scope_and_writes_need_the_hearings_permission(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $stranger = $this->practiceOwner();

        $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/cases/{$case->uuid}/court")->assertNotFound();
        $this->withHeaders($this->bearer($stranger))->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'X'])->assertNotFound();

        // Staff on the case team may read the record but not change it.
        $staff = $this->practiceMember($advocate, MembershipRole::Staff);
        $case->team()->attach($staff->id, ['added_by' => $advocate->id]);
        $this->withHeaders($this->bearer($staff))->getJson("/api/v1/cases/{$case->uuid}/court")->assertOk()
            ->assertJsonPath('data.can_manage', false);
        $this->withHeaders($this->bearer($staff))->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'X'])
            ->assertStatus(403)->assertJsonPath('code', 'permission_denied');

        // Clients have no court record endpoints.
        [, $client] = $this->portalClient($advocate);
        $this->withHeaders($this->bearer($client))->getJson("/api/v1/cases/{$case->uuid}/court")->assertStatus(403);
    }

    public function test_an_archived_case_keeps_its_court_record_but_refuses_changes(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'Disposed'])->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/archive")->assertOk();

        $this->withHeaders($headers)->getJson("/api/v1/cases/{$case->uuid}/court")->assertOk()
            ->assertJsonPath('data.tracking.court_status', 'Disposed')->assertJsonPath('data.can_manage', false);
        $this->withHeaders($headers)->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'Pending'])
            ->assertStatus(422)->assertJsonValidationErrors('case');
    }

    public function test_a_read_only_subscription_can_read_the_court_record_but_not_change_it(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $this->withHeaders($this->bearer($advocate))->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'Pending'])->assertOk();

        $this->enforceSubscriptions(trial: false);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}/court")->assertOk()
            ->assertJsonPath('data.tracking.court_status', 'Pending');
        $this->withHeaders($this->bearer($advocate))->putJson("/api/v1/cases/{$case->uuid}/court", ['court_status' => 'Disposed'])
            ->assertStatus(402)->assertJsonPath('code', 'subscription_read_only');
    }

    public function test_court_endpoints_disappear_when_the_feature_is_switched_off(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        config(['legalworkspace.features.court_tracker' => false]);

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}/court")
            ->assertNotFound()->assertJsonPath('code', 'court_tracker_disabled');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts/board')->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()
            ->assertJsonPath('data.widgets.court_tracker.status', 'unavailable');
    }
}

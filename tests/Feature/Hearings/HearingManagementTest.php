<?php

namespace Tests\Feature\Hearings;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\CaseActivity;
use App\Models\Hearing;
use App\Models\HearingReminder;
use App\Models\LegalCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class HearingManagementTest extends TestCase
{
    use AuthTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_advocate_schedules_a_hearing_with_court_courtroom_time_and_purpose(): void
    {
        $advocate = $this->practiceOwner();
        [$client] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client], ['court_name' => 'Saket District Court', 'judge_name' => 'Ms. R. Rao']);

        $response = $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/hearings", [
            'hearing_date' => '2026-12-20', 'hearing_time' => '10:30', 'courtroom' => ' Court 4 ',
            'purpose' => 'Framing of charges', 'notes' => 'Carry certified copies',
        ])->assertCreated();

        $response->assertJsonPath('data.hearing.hearing_date', '2026-12-20')
            ->assertJsonPath('data.hearing.hearing_time', '10:30')
            ->assertJsonPath('data.hearing.court_name', 'Saket District Court') // from the case
            ->assertJsonPath('data.hearing.judge_name', 'Ms. R. Rao')
            ->assertJsonPath('data.hearing.courtroom', 'Court 4')
            ->assertJsonPath('data.hearing.purpose', 'Framing of charges')
            ->assertJsonPath('data.hearing.notes', 'Carry certified copies')
            ->assertJsonPath('data.hearing.status', 'scheduled')
            ->assertJsonPath('data.hearing.case.uuid', $case->uuid)
            ->assertJsonMissingPath('data.hearing.id');

        $this->assertSame('2026-12-20', $case->fresh()->next_hearing_date->toDateString());
        $this->assertSame(1, CaseActivity::query()->where('case_id', $case->id)->where('type', 'hearing_scheduled')->count());

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}")
            ->assertJsonPath('data.case.next_hearing_date', '2026-12-20')
            ->assertJsonPath('data.counts.hearings', 1);
    }

    public function test_validation_rejects_bad_dates_and_times(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/hearings", [
            'hearing_date' => '20/12/2026', 'hearing_time' => '25:00', 'courtroom' => str_repeat('x', 101),
        ])->assertUnprocessable()->assertJsonValidationErrors(['hearing_date', 'hearing_time', 'courtroom']);
    }

    public function test_rescheduling_moves_the_case_date_and_logs_the_change(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);

        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-24', 'hearing_time' => '11:00'])
            ->assertOk()
            ->assertJsonPath('data.hearing.hearing_date', '2026-12-24')
            ->assertJsonPath('data.hearing.hearing_time', '11:00');

        $this->assertSame('2026-12-24', $case->fresh()->next_hearing_date->toDateString());
        $entry = CaseActivity::query()->where('case_id', $case->id)->where('type', 'hearing_date_changed')->sole();
        $this->assertSame(['from' => '2026-12-20', 'to' => '2026-12-24'], $entry->properties);
        $this->assertTrue((bool) $entry->client_visible);
    }

    public function test_adjournment_creates_the_next_hearing_and_keeps_the_history(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $first = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-10', 'courtroom' => 'Court 2', 'purpose' => 'Evidence']);

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/hearings/{$first}/outcome", [
            'status' => 'adjourned', 'adjournment_reason' => 'Presiding officer on leave',
            'outcome' => 'Matter not taken up', 'next_hearing' => ['hearing_date' => '2027-01-15', 'hearing_time' => '10:00', 'purpose' => 'Evidence'],
        ])->assertOk()
            ->assertJsonPath('data.hearing.status', 'adjourned')
            ->assertJsonPath('data.hearing.adjournment_reason', 'Presiding officer on leave')
            ->assertJsonPath('data.hearing.next.hearing_date', '2027-01-15');

        $this->assertSame('2027-01-15', $case->fresh()->next_hearing_date->toDateString());
        $next = Hearing::query()->where('case_id', $case->id)->where('status', 'scheduled')->sole();
        $this->assertSame('Court 2', $next->courtroom); // carried over
        $this->assertSame(Hearing::query()->where('uuid', $first)->value('id'), $next->previous_hearing_id);

        $history = $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}/hearings")->assertOk();
        $history->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.next', $next->uuid)
            ->assertJsonPath('data.items.0.hearing_date', '2027-01-15')
            ->assertJsonPath('data.items.0.previous.uuid', $first)
            ->assertJsonPath('data.items.1.status', 'adjourned');

        $entry = CaseActivity::query()->where('case_id', $case->id)->where('type', 'hearing_adjourned')->sole();
        $this->assertSame(['date' => '2026-12-10', 'next_date' => '2027-01-15', 'reason' => 'Presiding officer on leave'], $entry->properties);
    }

    public function test_held_hearing_without_a_next_date_clears_the_case_date_and_locks_its_date(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-09']);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/hearings/{$uuid}/outcome", ['status' => 'held', 'outcome' => 'Arguments heard; order reserved'])
            ->assertOk()->assertJsonPath('data.hearing.outcome', 'Arguments heard; order reserved');
        $this->assertNull($case->fresh()->next_hearing_date);

        $this->withHeaders($headers)->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-30'])
            ->assertStatus(409)->assertJsonPath('code', 'hearing_not_scheduled');
        $this->withHeaders($headers)->postJson("/api/v1/hearings/{$uuid}/outcome", ['status' => 'cancelled'])
            ->assertStatus(409);
        // The outcome text can still be corrected.
        $this->withHeaders($headers)->patchJson("/api/v1/hearings/{$uuid}", ['outcome' => 'Order reserved till 5 Jan'])
            ->assertOk()->assertJsonPath('data.hearing.outcome', 'Order reserved till 5 Jan');
    }

    public function test_next_hearing_must_come_after_this_one_and_cancel_takes_no_next_date(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $uuid = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20']);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson("/api/v1/hearings/{$uuid}/outcome", ['status' => 'adjourned', 'next_hearing' => ['hearing_date' => '2026-12-19']])
            ->assertUnprocessable()->assertJsonValidationErrors(['next_hearing.hearing_date']);
        $this->withHeaders($headers)->postJson("/api/v1/hearings/{$uuid}/outcome", ['status' => 'cancelled', 'next_hearing' => ['hearing_date' => '2026-12-29']])
            ->assertUnprocessable()->assertJsonValidationErrors(['next_hearing']);
        $this->withHeaders($headers)->postJson("/api/v1/hearings/{$uuid}/outcome", ['status' => 'scheduled'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_case_form_next_hearing_date_schedules_moves_and_cancels_the_next_hearing(): void
    {
        $advocate = $this->practiceOwner();
        $client = $this->clientOf($advocate);
        $headers = $this->bearer($advocate);
        $uuid = $this->withHeaders($headers)->postJson('/api/v1/cases', [
            'title' => 'Sharma v. State', 'category' => 'criminal', 'status' => 'active', 'priority' => 'normal',
            'client_ids' => [$client->uuid], 'next_hearing_date' => '2026-12-15', 'court_name' => 'Tis Hazari',
        ])->assertCreated()->json('data.case.uuid');
        $case = LegalCase::query()->where('uuid', $uuid)->sole();
        $this->assertSame('Tis Hazari', $case->hearings()->sole()->court_name);

        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$uuid}", ['next_hearing_date' => '2026-12-18'])->assertOk()
            ->assertJsonPath('data.case.next_hearing_date', '2026-12-18');
        $this->assertSame(1, $case->hearings()->count());
        $this->assertSame('2026-12-18', $case->hearings()->sole()->hearing_date->toDateString());

        $this->withHeaders($headers)->patchJson("/api/v1/cases/{$uuid}", ['next_hearing_date' => null])->assertOk()
            ->assertJsonPath('data.case.next_hearing_date', null);
        $this->assertSame('cancelled', $case->hearings()->sole()->status->value);
    }

    public function test_calendar_returns_hearings_in_a_range_and_limits_the_range(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $other = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-14', 'hearing_time' => '14:00']);
        $this->scheduleOn($advocate, $other, ['hearing_date' => '2026-12-14', 'hearing_time' => '10:30']);
        $this->scheduleOn($advocate, $other, ['hearing_date' => '2027-01-20']);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->getJson('/api/v1/hearings?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.hearing_time', '10:30')
            ->assertJsonPath('data.items.1.case.uuid', $case->uuid);
        $this->withHeaders($headers)->getJson('/api/v1/hearings?from=2026-12-01&to=2027-03-01')->assertUnprocessable();
        $this->withHeaders($headers)->getJson('/api/v1/hearings?from=2026-12-31&to=2026-12-01')->assertUnprocessable();
        $this->withHeaders($headers)->getJson('/api/v1/hearings?from=bad&to=2026-12-01')->assertUnprocessable();

        // List mode: upcoming by default, paginated.
        $this->withHeaders($headers)->getJson('/api/v1/hearings')->assertOk()
            ->assertJsonPath('data.pagination.total', 3)
            ->assertJsonPath('data.items.0.hearing_date', '2026-12-14');
    }

    public function test_hearings_follow_case_permissions(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner, MembershipRole::Advocate);
        $stranger = $this->practiceOwner();
        $ownersCase = $this->caseOf($owner, [$this->clientOf($owner)]);
        $uuid = $this->scheduleOn($owner, $ownersCase, ['hearing_date' => '2026-12-20']);

        foreach ([$member, $stranger] as $user) {
            $headers = $this->bearer($user);
            $this->withHeaders($headers)->getJson("/api/v1/hearings/{$uuid}")->assertNotFound();
            $this->withHeaders($headers)->patchJson("/api/v1/hearings/{$uuid}", ['hearing_date' => '2026-12-21'])->assertNotFound();
            $this->withHeaders($headers)->postJson("/api/v1/cases/{$ownersCase->uuid}/hearings", ['hearing_date' => '2026-12-21'])->assertNotFound();
            $this->withHeaders($headers)->getJson('/api/v1/hearings?from=2026-12-01&to=2026-12-31')->assertOk()->assertJsonCount(0, 'data.items');
        }

        $client = $this->makeUser(PlatformRole::Client);
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/hearings')->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/hearings')->assertUnauthorized();
    }

    public function test_archived_cases_take_no_new_hearings(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $case->forceFill(['archived_at' => now()])->save();

        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/hearings", ['hearing_date' => '2026-12-20'])
            ->assertStatus(409)->assertJsonPath('code', 'case_archived');
    }

    public function test_client_sees_their_case_hearings_without_private_notes(): void
    {
        $advocate = $this->practiceOwner();
        [$client, $user] = $this->portalClient($advocate);
        $case = $this->caseOf($advocate, [$client]);
        $otherCase = $this->caseOf($advocate, [$this->clientOf($advocate)]);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-20', 'notes' => 'Private strategy', 'courtroom' => 'Court 7']);
        $this->scheduleOn($advocate, $otherCase, ['hearing_date' => '2026-12-21']);
        $headers = $this->bearer($user);

        $items = $this->withHeaders($headers)->getJson("/api/v1/my/cases/{$case->uuid}/hearings")->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.courtroom', 'Court 7')
            ->json('data.items');
        $this->assertArrayNotHasKey('notes', $items[0]);

        $this->withHeaders($headers)->getJson('/api/v1/my/hearings')->assertOk()->assertJsonCount(1, 'data.items');
        $this->withHeaders($headers)->getJson("/api/v1/my/cases/{$otherCase->uuid}/hearings")->assertNotFound();

        // Client dashboard: next hearing with time and courtroom.
        $this->withHeaders($headers)->getJson('/api/v1/dashboard/client')->assertOk()
            ->assertJsonPath('data.widgets.next_hearing.data.case.date', '2026-12-20')
            ->assertJsonPath('data.widgets.next_hearing.data.case.courtroom', 'Court 7');
    }

    public function test_advocate_dashboard_lists_upcoming_hearings_with_time_and_courtroom(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)], ['title' => 'Verma v. Union']);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-08', 'hearing_time' => '11:15', 'courtroom' => 'Court 3', 'purpose' => 'Bail']);
        $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-01']); // outcome not recorded: overdue

        $widget = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets.hearings');
        $this->assertSame('ready', $widget['status']);
        $this->assertSame(1, $widget['data']['today']);
        $this->assertSame(1, $widget['data']['overdue']);
        $this->assertSame(['Verma v. Union', '11:15', 'Court 3', 'Bail'], [
            $widget['data']['items'][0]['title'], $widget['data']['items'][0]['time'],
            $widget['data']['items'][0]['courtroom'], $widget['data']['items'][0]['purpose'],
        ]);
        $this->assertSame(0, HearingReminder::query()->where('hearing_id', 0)->count());
    }

    public function test_validation_messages_are_translated_to_hindi(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)]);

        $errors = $this->withHeaders(['Accept-Language' => 'hi', ...$this->bearer($advocate)])
            ->postJson("/api/v1/cases/{$case->uuid}/hearings", ['hearing_date' => '10-12-2026', 'hearing_time' => '5pm'])
            ->assertUnprocessable()->json('errors');

        $this->assertSame('सुनवाई की तारीख का प्रारूप Y-m-d होना चाहिए।', $errors['hearing_date'][0]);
        $this->assertSame('सुनवाई का समय का प्रारूप H:i होना चाहिए।', $errors['hearing_time'][0]);
    }
}

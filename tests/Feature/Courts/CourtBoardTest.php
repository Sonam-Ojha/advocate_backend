<?php

namespace Tests\Feature\Courts;

use App\Enums\MembershipRole;
use App\Enums\NotificationChannel;
use App\Models\Court;
use App\Models\Courtroom;
use App\Models\CourtroomUpdate;
use App\Models\Hearing;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\CourtTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 12: the shared court directory, cause list entries, the live court
 * room board (community reports) and "your matter is coming up" notifications.
 */
class CourtBoardTest extends TestCase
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

    public function test_status_says_court_data_is_manual_and_who_may_report(): void
    {
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts/status')->assertOk()
            ->assertJsonPath('data.today', '2026-12-08')
            ->assertJsonPath('data.provider', null)
            ->assertJsonPath('data.reporting', ['mode' => 'all', 'state' => 'allowed'])
            ->assertJsonPath('data.approaching_items', 5)
            ->assertJsonPath('data.stale_minutes', 30)
            ->assertJsonPath('data.official.sms_prefix', 'ECOURTS');
    }

    public function test_advocates_build_the_shared_directory_without_duplicates(): void
    {
        $first = $this->practiceOwner();
        $second = $this->practiceOwner();

        $this->withHeaders($this->bearer($first))->getJson('/api/v1/courts')->assertOk()->assertJsonPath('data.items', []);

        $court = $this->withHeaders($this->bearer($first))->postJson('/api/v1/courts', [
            'name' => 'Tis Hazari Courts', 'type' => 'district_court', 'city' => 'Delhi',
        ])->assertCreated()->assertJsonPath('data.courtrooms', [])->json('data.uuid');

        // The same court written differently by someone else is the same row.
        $this->withHeaders($this->bearer($second))->postJson('/api/v1/courts', [
            'name' => '  tis  hazari COURTS ', 'type' => 'other', 'city' => 'delhi',
        ])->assertOk()->assertJsonPath('data.uuid', $court)->assertJsonPath('data.type', 'district_court');
        $this->assertSame(1, Court::query()->count());

        $room = $this->withHeaders($this->bearer($second))->postJson("/api/v1/courts/{$court}/courtrooms", ['name' => 'Court No. 12', 'judge_name' => 'Sh. A. Kumar'])
            ->assertCreated()->assertJsonPath('data.court.uuid', $court)->json('data.uuid');
        $this->withHeaders($this->bearer($first))->postJson("/api/v1/courts/{$court}/courtrooms", ['name' => 'court no 12'])
            ->assertOk()->assertJsonPath('data.uuid', $room);
        $this->assertSame(1, Courtroom::query()->count());

        $this->withHeaders($this->bearer($first))->getJson('/api/v1/courts?q=hazari')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.courtrooms.0.name', 'Court No. 12')
            ->assertJsonPath('data.pagination.total', 1);
        $this->withHeaders($this->bearer($first))->getJson('/api/v1/courts?q=mumbai')->assertOk()->assertJsonPath('data.items', []);

        $this->withHeaders($this->bearer($first))->postJson('/api/v1/courts', ['name' => 'X', 'type' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'type']);
    }

    public function test_a_case_is_listed_once_per_room_and_day_and_stays_inside_its_practice(): void
    {
        $advocate = $this->practiceOwner();
        $stranger = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $room = $this->courtroom();
        $hearing = $this->scheduleOn($advocate, $case, ['hearing_date' => '2026-12-10']);
        $headers = $this->bearer($advocate);

        $item = $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/cause-list", [
            'courtroom' => $room->uuid, 'list_date' => '2026-12-10', 'item_number' => 24, 'notes' => 'Supplementary list',
        ])->assertCreated()
            ->assertJsonPath('data.item_number', 24)
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.case.uuid', $case->uuid)
            ->assertJsonPath('data.courtroom.court.name', 'Delhi High Court')
            ->json('data.uuid');
        $this->assertDatabaseHas('cause_list_items', ['uuid' => $item, 'hearing_id' => Hearing::query()->where('uuid', $hearing)->value('id')]);

        // Saving the same case, room and day again changes the item number.
        $this->withHeaders($headers)->postJson("/api/v1/cases/{$case->uuid}/cause-list", ['courtroom' => $room->uuid, 'list_date' => '2026-12-10', 'item_number' => 31])
            ->assertOk()->assertJsonPath('data.uuid', $item)->assertJsonPath('data.item_number', 31)->assertJsonPath('data.notes', 'Supplementary list');

        $this->withHeaders($headers)->getJson('/api/v1/courts/cause-list')->assertOk()
            ->assertJsonPath('data.from', '2026-12-08')->assertJsonPath('data.today', '2026-12-08')
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.list_date', '2026-12-10');
        $this->withHeaders($headers)->getJson("/api/v1/cases/{$case->uuid}/court")->assertJsonPath('data.cause_list.0.uuid', $item);
        $this->withHeaders($headers)->getJson('/api/v1/courts/cause-list?from=2026-01-01&to=2026-12-31')->assertStatus(422)->assertJsonValidationErrors('to');

        // Another practice never sees or touches it.
        $this->withHeaders($this->bearer($stranger))->getJson('/api/v1/courts/cause-list')->assertOk()->assertJsonPath('data.items', []);
        $this->withHeaders($this->bearer($stranger))->patchJson("/api/v1/courts/cause-list/{$item}", ['item_number' => 1])->assertNotFound();
        $this->withHeaders($this->bearer($stranger))->deleteJson("/api/v1/courts/cause-list/{$item}")->assertNotFound();
        $this->withHeaders($this->bearer($stranger))->postJson("/api/v1/cases/{$case->uuid}/cause-list", ['courtroom' => $room->uuid, 'list_date' => '2026-12-10', 'item_number' => 2])
            ->assertNotFound();

        $this->withHeaders($this->bearer($advocate))->patchJson("/api/v1/courts/cause-list/{$item}", ['item_number' => 40])->assertOk()->assertJsonPath('data.item_number', 40);
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/courts/cause-list/{$item}")->assertOk();
        $this->assertDatabaseCount('cause_list_items', 0);
    }

    public function test_a_report_is_shared_with_every_advocate_with_time_reporter_and_community_source(): void
    {
        $reporter = $this->practiceOwner(['name' => 'Adv. Reporter']);
        $reader = $this->practiceOwner();
        $room = $this->courtroom();

        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/courts/board')->assertOk()
            ->assertJsonPath('data.date', '2026-12-08')->assertJsonPath('data.rooms', []);
        $this->withHeaders($this->bearer($reader))->getJson("/api/v1/courts/board/{$room->uuid}")->assertOk()
            ->assertJsonPath('data.room.current', null)->assertJsonPath('data.history', []);

        $this->reportRoom($reporter, $room, ['status' => 'in_progress', 'item_number' => 12, 'case_reference' => 'W.P.(C) 1234/2024', 'note' => 'Arguments going on'])
            ->assertCreated()
            ->assertJsonPath('data.room.current.status', 'in_progress')
            ->assertJsonPath('data.room.current.item_number', 12)
            ->assertJsonPath('data.room.current.source', 'community')
            ->assertJsonPath('data.room.current.provider', null);

        $board = $this->withHeaders($this->bearer($reader))->getJson('/api/v1/courts/board')->assertOk()
            ->assertJsonCount(1, 'data.rooms')
            ->assertJsonPath('data.rooms.0.name', 'Court No. 5')
            ->assertJsonPath('data.rooms.0.court.name', 'Delhi High Court')
            ->assertJsonPath('data.rooms.0.current.item_number', 12)
            ->assertJsonPath('data.rooms.0.current.case_reference', 'W.P.(C) 1234/2024')
            ->assertJsonPath('data.rooms.0.current.source', 'community')
            ->assertJsonPath('data.rooms.0.current.reported_by.name', 'Adv. Reporter')
            ->assertJsonPath('data.rooms.0.current.stale', false)
            ->assertJsonPath('data.rooms.0.my_items', []);
        $this->assertSame(now()->toIso8601String(), $board->json('data.rooms.0.current.reported_at'));
        // Name only: no contact details of the reporter.
        $this->assertSame(['uuid', 'name'], array_keys($board->json('data.rooms.0.current.reported_by')));

        // A later report replaces the current state; the earlier one stays in today's history.
        Carbon::setTestNow(now()->addMinutes(10));
        $this->reportRoom($reader, $room, ['status' => 'break', 'item_number' => 99, 'note' => 'Lunch'])->assertCreated()
            ->assertJsonPath('data.room.current.status', 'break')
            ->assertJsonPath('data.room.current.item_number', null)
            ->assertJsonCount(2, 'data.history');

        // After the stale limit the report is flagged; next day the board starts empty.
        Carbon::setTestNow(now()->addMinutes(45));
        $this->withHeaders($this->bearer($reader))->getJson("/api/v1/courts/board/{$room->uuid}")->assertJsonPath('data.room.current.stale', true);
        Carbon::setTestNow(now()->addDay());
        $this->withHeaders($this->bearer($reader))->getJson("/api/v1/courts/board/{$room->uuid}")->assertOk()
            ->assertJsonPath('data.date', '2026-12-09')->assertJsonPath('data.room.current', null)->assertJsonPath('data.history', []);
        $this->assertSame(2, CourtroomUpdate::query()->count());
    }

    public function test_a_report_needs_an_item_or_a_case_number_and_never_a_name(): void
    {
        $advocate = $this->practiceOwner();
        $room = $this->courtroom();

        $this->reportRoom($advocate, $room, ['status' => 'in_progress'])->assertStatus(422)->assertJsonValidationErrors('item_number');
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'case_reference' => 'Ramesh Kumar versus State'])
            ->assertStatus(422)->assertJsonValidationErrors('case_reference');
        $this->reportRoom($advocate, $room, ['status' => 'sleeping'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'item_number' => 0])->assertStatus(422);
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'case_reference' => 'CRL.A. 45/2025'])->assertCreated()
            ->assertJsonPath('data.room.current.item_number', null);
        $this->reportRoom($advocate, $room, ['status' => 'risen'])->assertCreated();

        // Clients cannot read or write the board.
        [, $client] = $this->portalClient($advocate);
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/courts/board')->assertStatus(403);
        $this->reportRoom($client, $room, ['status' => 'risen'])->assertStatus(403);
    }

    public function test_reporting_follows_the_mode_and_the_super_admins_decisions(): void
    {
        $admin = $this->superAdmin();
        $advocate = $this->practiceOwner();
        $room = $this->courtroom();

        // "all": allowed until blocked.
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'item_number' => 1])->assertCreated();
        $this->withHeaders($this->bearer($admin))->putJson("/api/v1/admin/courts/reporters/{$advocate->uuid}", ['status' => 'blocked'])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->withHeaders($this->bearer($admin))->putJson("/api/v1/admin/courts/reporters/{$advocate->uuid}", ['status' => 'blocked', 'reason' => 'Repeated wrong item numbers'])
            ->assertOk()->assertJsonPath('data.state', 'blocked')->assertJsonPath('data.decision.decided_by.uuid', $admin->uuid);
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'item_number' => 2])
            ->assertStatus(403)->assertJsonPath('code', 'court_reporting_blocked');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts/status')->assertJsonPath('data.reporting.state', 'blocked');
        // A blocked advocate still reads the board.
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/courts/board/{$room->uuid}")->assertOk()->assertJsonPath('data.room.current.item_number', 1);

        // "approved": only approved advocates.
        $this->withHeaders($this->bearer($admin))->deleteJson("/api/v1/admin/courts/reporters/{$advocate->uuid}")->assertOk()->assertJsonPath('data.decision', null);
        $this->withHeaders($this->bearer($admin))->patchJson('/api/v1/admin/courts/settings', ['reporting_mode' => 'approved'])->assertOk()
            ->assertJsonPath('data.reporting_mode', 'approved')->assertJsonPath('data.saved', true);
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'item_number' => 3])
            ->assertStatus(403)->assertJsonPath('code', 'court_reporting_approval_required');
        $this->withHeaders($this->bearer($admin))->putJson("/api/v1/admin/courts/reporters/{$advocate->uuid}", ['status' => 'approved'])->assertOk()
            ->assertJsonPath('data.state', 'allowed');
        $this->reportRoom($advocate, $room, ['status' => 'in_progress', 'item_number' => 3])->assertCreated();

        $this->assertSame(2, CourtroomUpdate::query()->count());
    }

    public function test_my_matters_on_the_board_are_private_and_show_how_far_the_room_is(): void
    {
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();
        $room = $this->courtroom();
        $quiet = $this->courtroom($room->court, 'Court No. 7');
        $elsewhere = $this->courtroom($this->court('Saket Courts', 'New Delhi'), 'Court No. 2');
        foreach ([[10, 'Now'], [13, 'Approaching'], [30, 'Waiting'], [4, 'Passed']] as [$number, $title]) {
            $this->listCase($this->caseOf($advocate, [], ['title' => $title]), $room, $number);
        }
        $this->listCase($this->caseOf($advocate, [], ['title' => 'Tomorrow']), $room, 2, '2026-12-09');
        $this->listCase($this->caseOf($advocate, [], ['title' => 'Quiet room']), $quiet, 8);
        $this->listCase($this->caseOf($other, [], ['title' => 'Other practice']), $room, 11);

        $this->reportRoom($other, $room, ['status' => 'in_progress', 'item_number' => 10])->assertCreated()
            ->assertJsonPath('data.room.my_items.0.case.title', 'Other practice')
            ->assertJsonPath('data.room.my_items.0.state', 'approaching');
        $this->reportRoom($other, $elsewhere, ['status' => 'risen'])->assertCreated();

        // My rooms first (even without a report), then other rooms with a report today.
        $rooms = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts/board')->assertOk()->json('data.rooms');
        $this->assertSame(['Court No. 5', 'Court No. 7', 'Court No. 2'], array_column($rooms, 'name'));
        $this->assertNull($rooms[1]['current']);
        $this->assertSame([['Quiet room', 'unknown', null]], array_map(fn ($i) => [$i['case']['title'], $i['state'], $i['ahead']], $rooms[1]['my_items']));
        $this->assertSame([], $rooms[2]['my_items']);
        $this->assertSame(
            [['Passed', 4, 'passed', null], ['Now', 10, 'now', 0], ['Approaching', 13, 'approaching', 3], ['Waiting', 30, 'waiting', 20]],
            array_map(fn ($i) => [$i['case']['title'], $i['item_number'], $i['state'], $i['ahead']], $rooms[0]['my_items']),
        );

        // One court: all its rooms; the cause list carries the same position for today's entries.
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/courts/board?court={$room->court->uuid}")->assertOk()
            ->assertJsonPath('data.court.name', 'Delhi High Court')->assertJsonCount(2, 'data.rooms');
        $list = $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/courts/cause-list')->assertOk()->json('data.items');
        $byTitle = collect($list)->keyBy('case.title');
        $this->assertSame('approaching', $byTitle['Approaching']['state']);
        $this->assertSame(10, $byTitle['Approaching']['current']['item_number']);
        $this->assertArrayNotHasKey('state', $byTitle['Tomorrow']);

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/dashboard/advocate')->assertOk()
            ->assertJsonPath('data.widgets.court_tracker.status', 'ready')
            ->assertJsonPath('data.widgets.court_tracker.data.date', '2026-12-08')
            ->assertJsonPath('data.widgets.court_tracker.data.listed_today', 5)
            ->assertJsonPath('data.widgets.court_tracker.data.rooms_reporting_today', 2)
            ->assertJsonPath('data.widgets.court_tracker.data.reporting_state', 'allowed')
            ->assertJsonPath('data.widgets.court_tracker.data.items.0.case.title', 'Passed');
    }

    public function test_advocates_are_told_once_when_their_matter_is_coming_up_and_when_it_is_called(): void
    {
        $owner = $this->practiceOwner();
        $junior = $this->practiceMember($owner, MembershipRole::JuniorAdvocate);
        $reporter = $this->practiceOwner();
        $room = $this->courtroom();
        $case = $this->caseOf($owner, [], ['title' => 'Sharma v. Union of India']);
        $case->team()->attach($junior->id, ['added_by' => $owner->id]);
        $this->listCase($case, $room, 15);
        $far = $this->caseOf($owner, [], ['title' => 'Far away']);
        $this->listCase($far, $room, 40);
        $tomorrow = $this->caseOf($owner, [], ['title' => 'Tomorrow']);
        $this->listCase($tomorrow, $room, 12, '2026-12-09');

        $kinds = fn () => NotificationDelivery::query()->where('channel', NotificationChannel::InApp->value)->orderBy('id')
            ->get()->map(fn (NotificationDelivery $d) => [$d->user_id, $d->kind])->all();

        // Item 5: ten ahead, outside the threshold of five.
        $this->reportRoom($reporter, $room, ['status' => 'in_progress', 'item_number' => 5])->assertCreated();
        $this->assertSame([], $kinds());

        // Item 11: four ahead → the responsible advocate and the case team are told, once.
        $this->reportRoom($reporter, $room, ['status' => 'in_progress', 'item_number' => 11])->assertCreated();
        $this->assertEqualsCanonicalizing([[$owner->id, 'court.case_approaching'], [$junior->id, 'court.case_approaching']], $kinds());
        $delivery = NotificationDelivery::query()->where('user_id', $owner->id)->where('channel', NotificationChannel::InApp->value)->sole();
        $this->assertSame('court_updates', $delivery->category->value);
        $this->assertSame(['case' => 'Sharma v. Union of India', 'court' => 'Delhi High Court', 'courtroom' => 'Court No. 5', 'item' => '15', 'current' => '11', 'ahead' => '4'], $delivery->params);

        $this->reportRoom($reporter, $room, ['status' => 'in_progress', 'item_number' => 13])->assertCreated();
        $this->reportRoom($reporter, $room, ['status' => 'break'])->assertCreated();
        $this->assertCount(2, $kinds());

        // Item 15: being heard → one more message each. Repeating the report sends nothing new.
        $this->reportRoom($reporter, $room, ['status' => 'in_progress', 'item_number' => 15])->assertCreated();
        $this->reportRoom($reporter, $room, ['status' => 'in_progress', 'item_number' => 15])->assertCreated();
        $this->assertCount(4, $kinds());
        $this->assertSame(2, NotificationDelivery::query()->where('kind', 'court.case_called')->where('channel', NotificationChannel::InApp->value)->count());

        // The advocate sees it in their notifications, in their language.
        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/account/notifications')->assertOk()
            ->assertJsonFragment(['kind' => 'court.case_called'])->assertJsonFragment(['kind' => 'court.case_approaching']);
        $this->assertStringContainsString('Sharma v. Union of India', __('notifications.court.case_called.title', $delivery->params));
        $this->assertStringContainsString('अधिवक्ता', __('notifications.court.case_approaching.body', $delivery->params, 'hi'));
    }

    public function test_the_reporter_is_not_notified_about_their_own_matter_and_can_mute_the_category(): void
    {
        $owner = $this->practiceOwner();
        $partner = $this->practiceMember($owner, MembershipRole::Admin);
        $room = $this->courtroom();
        $this->listCase($this->caseOf($owner), $room, 6);
        $mine = $this->caseOf($partner);
        $this->listCase($mine, $room, 7);

        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/account/notification-preferences')->assertOk()
            ->assertJsonFragment(['key' => 'court_updates']);

        $this->reportRoom($owner, $room, ['status' => 'in_progress', 'item_number' => 6])->assertCreated();

        // The owner reported: nothing about their own case; the partner hears about theirs.
        $this->assertSame(0, NotificationDelivery::query()->where('user_id', $owner->id)->count());
        $this->assertSame(['court.case_approaching'], NotificationDelivery::query()->where('user_id', $partner->id)
            ->where('channel', NotificationChannel::InApp->value)->pluck('kind')->all());
    }
}

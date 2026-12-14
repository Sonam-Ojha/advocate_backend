<?php

namespace Tests\Feature\Chambers;

use App\Enums\MembershipRole;
use App\Http\Resources\Hearings\HearingResource;
use App\Models\ChamberActivity;
use App\Models\Hearing;
use App\Models\HearingReminder;
use App\Models\NotificationDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 08: assigning cases, clients, hearings and tasks; shared documents; dashboards. */
class ChamberAssignmentTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, DocumentTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_junior_sees_only_assigned_cases_and_the_owner_assigns_a_case_team(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $senior = $this->joinChamber($chamber, MembershipRole::SeniorAdvocate);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $client = $this->chamberClient($chamber, $owner, ['name' => 'Ramesh Gupta']);
        $case = $this->chamberCase($chamber, $owner, [$client], ['title' => 'Gupta v. State']);
        $this->chamberCase($chamber, $owner, [], ['title' => 'Unrelated']);

        $juniorHeaders = $this->inPractice($junior, $chamber);
        $this->withHeaders($juniorHeaders)->getJson('/api/v1/cases')->assertJsonCount(0, 'data.items');
        $this->withHeaders($juniorHeaders)->getJson("/api/v1/cases/{$case->uuid}")->assertNotFound();
        $this->withHeaders($juniorHeaders)->getJson("/api/v1/clients/{$client->uuid}")->assertNotFound();
        // Seniors see the whole chamber by default.
        $this->withHeaders($this->inPractice($senior, $chamber))->getJson('/api/v1/cases')->assertJsonCount(2, 'data.items');

        // Assignment needs work.assign, and members of this chamber.
        $url = "/api/v1/cases/{$case->uuid}/assignment";
        $this->withHeaders($this->inPractice($junior, $chamber))->putJson($url, ['advocate_id' => $junior->uuid])->assertForbidden();
        $this->withHeaders($this->inPractice($owner, $chamber))->putJson($url, ['advocate_id' => $this->practiceOwner()->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors(['advocate_id']);

        $case = $this->withHeaders($this->inPractice($owner, $chamber))->putJson($url, ['advocate_id' => $senior->uuid, 'team' => [$junior->uuid]])
            ->assertOk()->json('data.case');
        $this->assertSame(['uuid' => $senior->uuid, 'name' => $senior->name], $case['advocate']);
        // An explicit team list is authoritative (the previous advocate stays only when no team is sent).
        $this->assertSame([$junior->uuid], array_column($case['team'], 'uuid'));

        $this->withHeaders($this->inPractice($junior, $chamber))->getJson('/api/v1/cases')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.title', 'Gupta v. State');
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson("/api/v1/clients/{$client->uuid}")->assertOk();
        // Read access only: juniors cannot edit the case (cases.manage).
        $this->withHeaders($this->inPractice($junior, $chamber))->patchJson("/api/v1/cases/{$case['uuid']}", ['title' => 'Edited'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'cases.manage');

        $this->assertTrue(NotificationDelivery::query()->where('user_id', $junior->id)->where('kind', 'chambers.case_assigned')->exists());
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $senior->id)->where('kind', 'chambers.case_assigned')->exists());
        $entry = ChamberActivity::query()->where('type', 'case_assigned')->sole();
        $this->assertSame($senior->uuid, $entry->properties['advocate']);

        // Client assignment.
        $this->withHeaders($this->inPractice($owner, $chamber))->putJson("/api/v1/clients/{$client->uuid}/assignment", ['advocate_id' => $senior->uuid])
            ->assertOk()->assertJsonPath('data.client.advocate.uuid', $senior->uuid);

        // Removing the junior from the team removes access.
        $this->withHeaders($this->inPractice($owner, $chamber))->putJson($url, ['advocate_id' => $senior->uuid, 'team' => []])->assertOk();
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson("/api/v1/cases/{$case['uuid']}")->assertNotFound();
    }

    public function test_hearing_assignment_adds_the_member_to_the_team_and_to_reminders(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $case = $this->chamberCase($chamber, $owner, [], ['title' => 'Bail application']);
        $ownerHeaders = $this->inPractice($owner, $chamber);

        $hearing = $this->withHeaders($ownerHeaders)->postJson("/api/v1/cases/{$case->uuid}/hearings", [
            'hearing_date' => '2026-12-20', 'assigned_to' => $junior->uuid,
        ])->assertCreated()->json('data.hearing');
        $this->assertSame(['uuid' => $junior->uuid, 'name' => $junior->name], $hearing['assignee']);

        // Reminders go to the responsible advocate and the assignee.
        $this->assertEqualsCanonicalizing([$owner->id, $junior->id], HearingReminder::query()->distinct()->pluck('user_id')->all());
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $junior->id)->where('kind', 'chambers.hearing_assigned')->exists());

        // The junior can now open the case and the hearing, and record its outcome (hearings.manage).
        $juniorHeaders = $this->inPractice($junior, $chamber);
        $this->withHeaders($juniorHeaders)->getJson("/api/v1/cases/{$case->uuid}")->assertOk();
        $this->withHeaders($juniorHeaders)->getJson('/api/v1/hearings')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.assignee.uuid', $junior->uuid);
        // ...but cannot give it to someone else (work.assign).
        $this->withHeaders($juniorHeaders)->patchJson("/api/v1/hearings/{$hearing['uuid']}", ['assigned_to' => $owner->uuid])
            ->assertForbidden()->assertJsonPath('meta.permission', 'work.assign');
        $next = $this->withHeaders($juniorHeaders)->postJson("/api/v1/hearings/{$hearing['uuid']}/outcome", [
            'status' => 'adjourned', 'adjournment_reason' => 'Judge on leave', 'next_hearing' => ['hearing_date' => '2027-01-10'],
        ])->assertOk()->json('data.hearing.next.uuid');
        // The next date stays with the junior.
        $this->withHeaders($juniorHeaders)->getJson("/api/v1/hearings/{$next}")->assertJsonPath('data.hearing.assignee.uuid', $junior->uuid);

        // Unassigning: the junior no longer gets reminders for it.
        $this->withHeaders($ownerHeaders)->patchJson("/api/v1/hearings/{$next}", ['assigned_to' => null])->assertOk()->assertJsonPath('data.hearing.assignee', null);
        $this->assertSame(0, HearingReminder::query()->where('user_id', $junior->id)->where('status', 'pending')->count());
        // Clients never see the assignee.
        $this->assertArrayNotHasKey('assignee', (new HearingResource(Hearing::query()->where('uuid', $next)->first()))->forClient()->resolve(request()));
    }

    public function test_task_assignment_needs_work_assign_and_adds_the_assignee_to_the_case_team(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $advocate = $this->joinChamber($chamber, MembershipRole::Advocate);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $case = $this->chamberCase($chamber, $advocate, [], ['title' => 'Property dispute']);

        // An advocate (no work.assign) creates tasks for themselves only.
        $this->withHeaders($this->inPractice($advocate, $chamber))->postJson('/api/v1/tasks', [
            'title' => 'Draft notice', 'priority' => 'high', 'case_id' => $case->uuid, 'assigned_to' => $junior->uuid,
        ])->assertForbidden();
        $this->withHeaders($this->inPractice($advocate, $chamber))->getJson('/api/v1/practice/members')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.role', 'advocate');

        $members = $this->withHeaders($this->inPractice($owner, $chamber))->getJson('/api/v1/practice/members')->json('data.items');
        $this->assertCount(3, $members);
        $task = $this->withHeaders($this->inPractice($owner, $chamber))->postJson('/api/v1/tasks', [
            'title' => 'File vakalatnama', 'priority' => 'urgent', 'case_id' => $case->uuid, 'assigned_to' => $junior->uuid,
        ])->assertCreated()->json('data.task.uuid');

        $this->withHeaders($this->inPractice($junior, $chamber))->getJson("/api/v1/tasks/{$task}")->assertOk();
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson("/api/v1/cases/{$case->uuid}")->assertOk();
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $junior->id)->where('kind', 'chambers.task_assigned')->exists());
        $this->assertSame(1, ChamberActivity::query()->where('type', 'task_assigned')->count());
    }

    public function test_shared_case_documents_follow_the_case_team_and_restricted_permission(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $senior = $this->joinChamber($chamber, MembershipRole::SeniorAdvocate);
        $case = $this->chamberCase($chamber, $owner, [], ['title' => 'Writ petition']);
        $case->team()->attach($junior->id, ['added_by' => $owner->id]);
        $ownerHeaders = $this->inPractice($owner, $chamber);

        $open = $this->uploadOne($ownerHeaders, $case, ['title' => 'Petition draft']);
        $restricted = $this->uploadOne($ownerHeaders, $case, ['title' => 'Strategy note', 'access_level' => 'restricted']);

        $juniorHeaders = $this->inPractice($junior, $chamber);
        $titles = fn (array $headers) => collect($this->as($headers)->getJson('/api/v1/documents')->assertOk()->json('data.items'))->pluck('title')->sort()->values()->all();
        $this->assertSame(['Petition draft'], $titles($juniorHeaders));
        $this->withHeaders($juniorHeaders)->getJson("/api/v1/documents/{$restricted}")->assertNotFound();
        $this->withHeaders($juniorHeaders)->get("/api/v1/documents/{$open}/download")->assertOk();
        // Juniors upload (documents.upload) but cannot share with clients (documents.share).
        $this->withHeaders($juniorHeaders)->putJson("/api/v1/documents/{$open}/shares", ['clients' => []])
            ->assertForbidden()->assertJsonPath('meta.permission', 'documents.share');
        $this->assertSame(['Petition draft', 'Strategy note'], $titles($this->inPractice($senior, $chamber)));

        // A chamber member's own practice documents never show up in the chamber.
        $ownCase = $this->caseOf($junior);
        $this->uploadOne($this->bearer($junior), $ownCase, ['title' => 'Private matter']);
        $this->assertSame(['Petition draft', 'Strategy note'], $titles($ownerHeaders));
    }

    public function test_chamber_dashboard_reports_totals_and_member_workload(): void
    {
        $owner = $this->practiceOwner(['name' => 'Anil Mehta']);
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $case = $this->chamberCase($chamber, $owner, [$this->chamberClient($chamber, $owner)], ['status' => 'active']);
        $case->team()->attach($junior->id, ['added_by' => $owner->id]);
        $ownerHeaders = $this->inPractice($owner, $chamber);
        $this->withHeaders($ownerHeaders)->postJson("/api/v1/cases/{$case->uuid}/hearings", ['hearing_date' => '2026-12-10', 'assigned_to' => $junior->uuid])->assertCreated();
        $this->withHeaders($ownerHeaders)->postJson('/api/v1/tasks', ['title' => 'Overdue', 'priority' => 'normal', 'due_date' => '2026-12-01', 'assigned_to' => $junior->uuid])->assertCreated();
        $this->withHeaders($ownerHeaders)->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", ['contact' => '+919855555555', 'role' => 'advocate'])->assertCreated();

        $data = $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/dashboard")->assertOk()->json('data');
        $this->assertSame(2, $data['totals']['members']);
        $this->assertSame(1, $data['totals']['junior_advocates']);
        $this->assertSame(1, $data['totals']['pending_invitations']);
        $this->assertSame(1, $data['totals']['active_cases']);
        $this->assertSame(1, $data['totals']['hearings_this_week']);
        $this->assertSame([1, 1], [$data['totals']['open_tasks'], $data['totals']['overdue_tasks']]);

        $workload = collect($data['members'])->keyBy('user.uuid');
        $this->assertSame(1, $workload[$junior->uuid]['active_cases']);
        $this->assertSame(1, $workload[$junior->uuid]['hearings_next_7_days']);
        $this->assertSame(1, $workload[$junior->uuid]['overdue_tasks']);
        $this->assertSame('junior_advocate', $workload[$junior->uuid]['role']);
        $this->assertNotNull($workload[$owner->uuid]['last_activity_at']);

        $this->withHeaders($this->bearer($junior))->getJson("/api/v1/chambers/{$chamber->uuid}/dashboard")
            ->assertForbidden()->assertJsonPath('meta.permission', 'chamber.statistics');

        // Advocate dashboard widget: invitations, memberships and the current chamber's workload.
        $widget = $this->as($ownerHeaders)->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets.chambers');
        $this->assertSame('ready', $widget['status']);
        $this->assertSame($chamber->uuid, $widget['data']['current']['uuid']);
        $this->assertSame(1, $widget['data']['current']['pending_invitations']);
        $this->assertCount(2, $widget['data']['current']['workload']);
        $this->assertNull($this->withHeaders($this->inPractice($junior, $chamber))->getJson('/api/v1/dashboard/advocate')->json('data.widgets.chambers.data.current'));
        // Dashboard counts follow the junior's assigned work only.
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson('/api/v1/dashboard/advocate')
            ->assertJsonPath('data.widgets.cases.data.total', 1)
            ->assertJsonPath('data.widgets.tasks.data.overdue', 1);
    }

    public function test_chamber_messages_are_translated_to_hindi(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);

        $this->withHeaders($this->bearer($junior) + ['Accept-Language' => 'hi'])->getJson("/api/v1/chambers/{$chamber->uuid}/audit")
            ->assertForbidden()->assertJsonPath('message', __('chambers.permission_denied', [], 'hi'));
        $this->withHeaders($this->bearer($owner) + ['Accept-Language' => 'hi'])->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", ['contact' => 'xyz', 'role' => 'advocate'])
            ->assertUnprocessable()->assertJsonPath('errors.contact.0', __('chambers.validation.contact', [], 'hi'));
        $this->assertNotSame(__('chambers.permission_denied', [], 'en'), __('chambers.permission_denied', [], 'hi'));
    }
}

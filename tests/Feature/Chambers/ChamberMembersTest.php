<?php

namespace Tests\Feature\Chambers;

use App\Enums\MembershipRole;
use App\Models\ChamberActivity;
use App\Models\Hearing;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 08: roles, permissions, removal with reassignment, leaving, activity and audit. */
class ChamberMembersTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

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

    /** A valid new-case payload with a client of the practice. */
    private function casePayload(Organization $practice, User $advocate, string $title): array
    {
        return [
            'title' => $title, 'category' => 'civil', 'status' => 'active', 'priority' => 'normal',
            'client_ids' => [$this->chamberClient($practice, $advocate)->uuid],
        ];
    }

    public function test_role_and_custom_permissions_change_what_a_member_can_do(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $junior = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $this->chamberCase($chamber, $owner, [], ['title' => 'Owner matter']);
        $url = "/api/v1/chambers/{$chamber->uuid}/members/{$junior->uuid}";

        // Junior: no cases.manage, sees only assigned work.
        $this->withHeaders($this->inPractice($junior, $chamber))->postJson('/api/v1/cases', $this->casePayload($chamber, $owner, 'Nope'))
            ->assertForbidden()->assertJsonPath('meta.permission', 'cases.manage');
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson('/api/v1/cases')->assertJsonCount(0, 'data.items');

        // Custom permissions for this member only.
        $this->withHeaders($this->bearer($owner))->patchJson($url, ['permissions' => ['practice.view_all', 'cases.manage', 'bogus']])
            ->assertUnprocessable()->assertJsonValidationErrors(['permissions.2']);
        $this->withHeaders($this->bearer($owner))->patchJson($url, ['permissions' => ['practice.view_all', 'cases.manage']])
            ->assertOk()->assertJsonPath('data.member.custom_permissions', true)
            ->assertJsonPath('data.member.permissions', ['practice.view_all', 'cases.manage']);
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson('/api/v1/cases')->assertJsonCount(1, 'data.items');

        // Back to the role's permissions, then promote.
        $this->withHeaders($this->bearer($owner))->patchJson($url, ['permissions' => null])->assertJsonPath('data.member.custom_permissions', false);
        $this->withHeaders($this->bearer($owner))->patchJson($url, ['role' => 'senior_advocate'])->assertOk()->assertJsonPath('data.member.role', 'senior_advocate');
        $this->withHeaders($this->inPractice($junior, $chamber))->getJson('/api/v1/cases')->assertJsonCount(1, 'data.items');

        $this->assertSame(
            ['member_permissions_changed', 'member_permissions_changed', 'member_role_changed'],
            ChamberActivity::query()->where('subject_user_id', $junior->id)->orderBy('id')->pluck('type')->map->value->all(),
        );
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $junior->id)->where('kind', 'chambers.role_changed')->exists());

        // Guard rails.
        $this->withHeaders($this->bearer($owner))->patchJson("/api/v1/chambers/{$chamber->uuid}/members/{$owner->uuid}", ['role' => 'staff'])
            ->assertStatus(409)->assertJsonPath('code', 'owner_locked');
        $this->withHeaders($this->bearer($junior))->patchJson("/api/v1/chambers/{$chamber->uuid}/members/{$junior->uuid}", ['role' => 'staff'])
            ->assertForbidden();
        $this->withHeaders($this->bearer($owner))->patchJson($url, ['role' => 'owner'])->assertUnprocessable();
    }

    public function test_role_permissions_are_configurable_per_chamber(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $otherChamber = $this->chamberOf($this->practiceOwner(), 'Other Chambers');
        $staff = $this->joinChamber($chamber, MembershipRole::Staff);
        $this->joinChamber($otherChamber, MembershipRole::Staff, $staff);
        $roles = "/api/v1/chambers/{$chamber->uuid}/roles";

        $data = $this->withHeaders($this->bearer($staff))->getJson($roles)->assertOk()->json('data');
        $this->assertSame(['owner', 'admin', 'senior_advocate', 'advocate', 'junior_advocate', 'staff'], array_column($data['roles'], 'role'));
        // Phase 13 added finances.view and finances.manage.
        $this->assertCount(14, $data['permissions']);
        $this->assertSame(['documents.upload'], $data['roles'][5]['permissions']);

        $this->withHeaders($this->bearer($staff))->putJson("{$roles}/staff", ['permissions' => []])->assertForbidden();
        $this->withHeaders($this->bearer($owner))->putJson("{$roles}/owner", ['permissions' => []])->assertUnprocessable();
        $this->withHeaders($this->bearer($owner))->putJson("{$roles}/staff", ['permissions' => ['documents.upload', 'practice.view_all']])
            ->assertOk()->assertJsonPath('data.roles.5.customized', true)
            ->assertJsonPath('data.roles.5.permissions', ['practice.view_all', 'documents.upload']);

        $this->withHeaders($this->bearer($staff))->getJson("/api/v1/chambers/{$chamber->uuid}")
            ->assertJsonPath('data.chamber.permissions', ['practice.view_all', 'documents.upload']);
        // Only this chamber changed.
        $this->withHeaders($this->bearer($staff))->getJson("/api/v1/chambers/{$otherChamber->uuid}")
            ->assertJsonPath('data.chamber.permissions', ['documents.upload']);

        $this->withHeaders($this->bearer($owner))->deleteJson("{$roles}/staff")->assertOk()->assertJsonPath('data.roles.5.customized', false);
        $this->assertSame(['role_permissions_changed', 'role_permissions_reset'], ChamberActivity::query()
            ->whereIn('type', ['role_permissions_changed', 'role_permissions_reset'])->orderBy('id')->pluck('type')->map->value->all());
    }

    public function test_removing_a_member_reassigns_their_work_and_revokes_access_at_once(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $colleague = $this->joinChamber($chamber, MembershipRole::Advocate);
        $client = $this->chamberClient($chamber, $member);
        $case = $this->chamberCase($chamber, $member, [$client], ['title' => 'Member matter']);
        $teamCase = $this->chamberCase($chamber, $owner, [], ['title' => 'Team matter']);
        $teamCase->team()->attach($member->id);
        $hearing = $this->withHeaders($this->inPractice($member, $chamber))->postJson("/api/v1/cases/{$case->uuid}/hearings", ['hearing_date' => '2026-12-20'])
            ->assertCreated()->json('data.hearing.uuid');
        Hearing::query()->where('uuid', $hearing)->update(['assigned_to' => $member->id]);
        $task = Task::query()->forceCreate([
            'organization_id' => $chamber->id, 'title' => 'Draft reply', 'priority' => 'normal', 'status' => 'open',
            'created_by' => $owner->id, 'assigned_to' => $member->id,
        ]);
        $ownCase = $this->caseOf($member, [], ['title' => 'Member own practice']);
        $memberHeaders = $this->inPractice($member, $chamber);
        $this->withHeaders($memberHeaders)->getJson('/api/v1/cases')->assertOk()->assertJsonCount(2, 'data.items');

        $url = "/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}";
        $this->withHeaders($this->bearer($owner))->deleteJson($url, ['reassign_to' => $this->practiceOwner()->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors(['reassign_to']);
        $this->withHeaders($this->bearer($colleague))->deleteJson($url)->assertForbidden();

        $this->withHeaders($this->bearer($owner))->deleteJson($url, ['reassign_to' => $colleague->uuid])
            ->assertOk()->assertJsonPath('data.reassigned', ['cases' => 1, 'clients' => 1, 'hearings' => 1, 'tasks' => 1]);

        $this->assertSame($colleague->id, (int) $case->refresh()->advocate_id);
        $this->assertSame($colleague->id, (int) $client->refresh()->advocate_id);
        $this->assertSame($colleague->id, (int) Hearing::query()->where('uuid', $hearing)->value('assigned_to'));
        $this->assertSame($colleague->id, (int) $task->refresh()->assigned_to);
        $this->assertFalse($teamCase->team()->where('users.id', $member->id)->exists());
        $this->assertTrue($teamCase->team()->where('users.id', $colleague->id)->exists());

        // Access ends immediately; their own practice is untouched.
        $this->withHeaders($this->inPractice($member, $chamber))->getJson('/api/v1/cases')->assertForbidden()->assertJsonPath('code', 'practice_unavailable');
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chambers/{$chamber->uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/cases/{$ownCase->uuid}")->assertOk();
        $this->assertSame([$this->ownPractice($member)->uuid], array_column($this->withHeaders($this->bearer($member))->getJson('/api/v1/practices')->json('data.items'), 'uuid'));
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $member->id)->where('kind', 'chambers.removed')->exists());

        $entry = ChamberActivity::query()->where('type', 'member_removed')->sole();
        $this->assertSame($colleague->uuid, $entry->properties['reassigned_to']);
        // The removed member's history stays readable for the chamber.
        $this->withHeaders($this->bearer($owner))->getJson("{$url}/activity")->assertOk()
            ->assertJsonPath('data.items.0.type', 'member_removed');
        $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/members")->assertJsonCount(2, 'data.items');
    }

    public function test_members_can_leave_but_the_owner_cannot(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::JuniorAdvocate);
        $case = $this->chamberCase($chamber, $member);

        $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chambers/{$chamber->uuid}/leave")
            ->assertStatus(409)->assertJsonPath('code', 'owner_cannot_leave');
        $this->withHeaders($this->bearer($owner))->deleteJson("/api/v1/chambers/{$chamber->uuid}/members/{$owner->uuid}")
            ->assertStatus(409)->assertJsonPath('code', 'owner_locked');

        $this->withHeaders($this->bearer($member))->postJson("/api/v1/chambers/{$chamber->uuid}/leave")
            ->assertOk()->assertJsonPath('data.reassigned.cases', 1);
        $this->assertSame($owner->id, (int) $case->refresh()->advocate_id);
        $this->assertSame('member_left', ChamberActivity::query()->latest('id')->first()->type->value);
        $this->withHeaders($this->inPractice($member, $chamber))->getJson('/api/v1/tasks')->assertForbidden();
    }

    public function test_activity_history_and_audit_log_are_permission_checked_and_isolated(): void
    {
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $member = $this->joinChamber($chamber, MembershipRole::Advocate);
        $other = $this->chamberOf($this->practiceOwner(), 'Other Chambers');
        $this->joinChamber($other, MembershipRole::Advocate, $member);

        // Work in the chamber and in the other chamber.
        $case = $this->withHeaders($this->inPractice($member, $chamber))->postJson('/api/v1/cases', $this->casePayload($chamber, $member, 'Chamber work'))->assertCreated()->json('data.case.uuid');
        $this->withHeaders($this->inPractice($member, $chamber))->postJson("/api/v1/cases/{$case}/timeline", [
            'title' => 'Site inspection', 'occurred_on' => now()->toDateString(), 'client_visible' => false,
        ])->assertCreated();
        $this->withHeaders($this->inPractice($member, $other))->postJson('/api/v1/cases', $this->casePayload($other, $member, 'Elsewhere'))->assertCreated();

        $feed = $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}/activity")->assertOk()->json('data');
        $this->assertSame(['case'], array_values(array_unique(array_column($feed['items'], 'source'))));
        $this->assertSame(['Chamber work'], array_values(array_unique(array_column(array_column($feed['items'], 'case'), 'title'))));
        $this->assertNull($feed['next_before']);
        $event = collect($feed['items'])->firstWhere('type', 'event');
        $this->assertSame('Site inspection', $event['properties']['title']);

        // Yourself: allowed; another member without chamber.statistics: refused.
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}/activity")->assertOk();
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chambers/{$chamber->uuid}/members/{$owner->uuid}/activity")
            ->assertForbidden()->assertJsonPath('meta.permission', 'chamber.statistics');

        // Audit log: owners (audit.view) only, filters, never another chamber's entries.
        $this->withHeaders($this->bearer($owner))->patchJson("/api/v1/chambers/{$chamber->uuid}/members/{$member->uuid}", ['role' => 'junior_advocate'])->assertOk();
        $audit = $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/audit")->assertOk()->json('data');
        $this->assertSame(['member_role_changed', 'chamber_created'], array_column($audit['items'], 'type'));
        $this->assertSame(['uuid' => $member->uuid, 'name' => $member->name], $audit['items'][0]['subject_user']);
        $this->assertSame(['from' => 'advocate', 'to' => 'junior_advocate'], $audit['items'][0]['properties']);
        $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/audit?type=chamber_created")->assertJsonCount(1, 'data.items');
        $this->withHeaders($this->bearer($owner))->getJson("/api/v1/chambers/{$chamber->uuid}/audit?member={$member->uuid}")->assertJsonCount(1, 'data.items');
        $this->withHeaders($this->bearer($member))->getJson("/api/v1/chambers/{$chamber->uuid}/audit")->assertForbidden();
    }

    public function test_activity_history_pages_with_a_cursor(): void
    {
        config(['legalworkspace.chambers.activity_per_page' => 2]);
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $case = $this->chamberCase($chamber, $owner);
        foreach (range(1, 5) as $i) {
            Carbon::setTestNow(now()->addMinute());
            $this->withHeaders($this->inPractice($owner, $chamber))->postJson("/api/v1/cases/{$case->uuid}/timeline", ['title' => "Step {$i}", 'occurred_on' => '2026-12-01', 'client_visible' => false])->assertCreated();
        }
        $url = "/api/v1/chambers/{$chamber->uuid}/members/{$owner->uuid}/activity";

        $seen = [];
        $before = null;
        do {
            $page = $this->withHeaders($this->bearer($owner))->getJson($url.($before ? '?before='.urlencode($before) : ''))->assertOk()->json('data');
            $seen = [...$seen, ...array_column($page['items'], 'type')];
            $before = $page['next_before'];
        } while ($before !== null);

        $this->assertCount(6, $seen); // five timeline events and chamber_created
        $this->assertSame('chamber_created', end($seen));
    }
}

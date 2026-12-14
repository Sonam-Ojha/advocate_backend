<?php

namespace Tests\Feature\Tasks;

use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\Task;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\AuthTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

class TaskManagementTest extends TestCase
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

    private function addTask(array $headers, array $data): string
    {
        return $this->withHeaders($headers)->postJson('/api/v1/tasks', $data + ['priority' => 'normal'])->assertCreated()->json('data.task.uuid');
    }

    public function test_advocate_creates_a_task_with_priority_deadline_and_case(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [$this->clientOf($advocate)], ['title' => 'Kapoor v. Kapoor']);

        $response = $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/tasks', [
            'title' => '  Draft written statement ', 'description' => 'Para-wise reply', 'priority' => 'urgent',
            'due_date' => '2026-12-10', 'due_time' => '17:00', 'case_id' => $case->uuid,
        ])->assertCreated();

        $response->assertJsonPath('data.task.title', 'Draft written statement')
            ->assertJsonPath('data.task.priority', 'urgent')
            ->assertJsonPath('data.task.status', 'open')
            ->assertJsonPath('data.task.due_date', '2026-12-10')
            ->assertJsonPath('data.task.due_time', '17:00')
            ->assertJsonPath('data.task.overdue', false)
            ->assertJsonPath('data.task.case.title', 'Kapoor v. Kapoor')
            ->assertJsonPath('data.task.assignee.uuid', $advocate->uuid)
            ->assertJsonMissingPath('data.task.id');

        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/cases/{$case->uuid}")->assertJsonPath('data.counts.tasks', 1);
    }

    public function test_validation(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->postJson('/api/v1/tasks', ['title' => 'ab', 'priority' => 'asap', 'due_date' => '10-12-2026', 'due_time' => '5pm'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'priority', 'due_date', 'due_time']);
        $this->withHeaders($headers)->postJson('/api/v1/tasks', ['title' => 'Call client', 'priority' => 'low', 'due_time' => '10:00'])
            ->assertUnprocessable()->assertJsonValidationErrors(['due_time']);
        $other = $this->practiceOwner();
        $foreignCase = $this->caseOf($other, [$this->clientOf($other)]);
        $this->withHeaders($headers)->postJson('/api/v1/tasks', ['title' => 'Call client', 'priority' => 'low', 'case_id' => $foreignCase->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors(['case_id']);
        $this->withHeaders($headers)->postJson('/api/v1/tasks', ['title' => 'Call client', 'priority' => 'low', 'assigned_to' => $other->uuid])
            ->assertUnprocessable()->assertJsonValidationErrors(['assigned_to']);
    }

    public function test_complete_reopen_edit_and_delete(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);
        $uuid = $this->addTask($headers, ['title' => 'File vakalatnama', 'due_date' => '2026-12-05']);

        $this->withHeaders($headers)->getJson("/api/v1/tasks/{$uuid}")->assertJsonPath('data.task.overdue', true);
        $this->withHeaders($headers)->postJson("/api/v1/tasks/{$uuid}/complete")->assertOk()
            ->assertJsonPath('data.task.status', 'completed')->assertJsonPath('data.task.overdue', false);
        $this->assertNotNull(Task::query()->where('uuid', $uuid)->value('completed_at'));
        $this->withHeaders($headers)->postJson("/api/v1/tasks/{$uuid}/reopen")->assertOk()->assertJsonPath('data.task.status', 'open');
        $this->assertNull(Task::query()->where('uuid', $uuid)->value('completed_at'));

        $this->withHeaders($headers)->patchJson("/api/v1/tasks/{$uuid}", ['status' => 'in_progress', 'priority' => 'high', 'due_date' => null])->assertOk()
            ->assertJsonPath('data.task.status', 'in_progress')->assertJsonPath('data.task.due_date', null);
        $this->withHeaders($headers)->deleteJson("/api/v1/tasks/{$uuid}")->assertOk();
        $this->withHeaders($headers)->getJson("/api/v1/tasks/{$uuid}")->assertNotFound();
    }

    public function test_list_filters_and_sorting(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);
        $this->addTask($headers, ['title' => 'Overdue filing', 'due_date' => '2026-12-01', 'priority' => 'high']);
        $this->addTask($headers, ['title' => 'Due today', 'due_date' => '2026-12-08', 'priority' => 'low']);
        $this->addTask($headers, ['title' => 'Next week', 'due_date' => '2026-12-12']);
        $this->addTask($headers, ['title' => 'Someday']);
        $done = $this->addTask($headers, ['title' => 'Finished', 'due_date' => '2026-12-02']);
        $this->withHeaders($headers)->postJson("/api/v1/tasks/{$done}/complete")->assertOk();

        $titles = fn (string $query) => collect($this->withHeaders($headers)->getJson('/api/v1/tasks'.$query)->assertOk()->json('data.items'))->pluck('title')->all();

        $this->assertSame(['Overdue filing', 'Due today', 'Next week', 'Someday'], $titles(''));
        $this->assertSame(['Overdue filing'], $titles('?due=overdue'));
        $this->assertSame(['Due today'], $titles('?due=today'));
        $this->assertSame(['Due today', 'Next week'], $titles('?due=week'));
        $this->assertSame(['Someday'], $titles('?due=none'));
        $this->assertSame(['Finished'], $titles('?status=completed'));
        $this->assertSame(['Overdue filing'], $titles('?priority=high'));
        $this->assertSame(['Next week'], $titles('?q=week'));
        $this->assertCount(5, $titles('?status=all'));

        // Calendar range (completed included, undated excluded).
        $this->assertSame(['Overdue filing', 'Finished', 'Due today'], $titles('?status=all&from=2026-12-01&to=2026-12-08'));
        $this->withHeaders($headers)->getJson('/api/v1/tasks?from=2026-12-01&to=2027-06-01')->assertUnprocessable();
    }

    public function test_members_see_their_own_tasks_and_owners_see_and_assign_all(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner, MembershipRole::Advocate);
        $ownerHeaders = $this->bearer($owner);
        $ownTask = $this->addTask($ownerHeaders, ['title' => 'Owner only']);
        $assigned = $this->addTask($ownerHeaders, ['title' => 'For the member', 'assigned_to' => $member->uuid]);

        $memberHeaders = $this->bearer($member);
        $this->assertSame(['For the member'], collect($this->withHeaders($memberHeaders)->getJson('/api/v1/tasks')->json('data.items'))->pluck('title')->all());
        $this->withHeaders($memberHeaders)->getJson("/api/v1/tasks/{$ownTask}")->assertNotFound();
        $this->withHeaders($memberHeaders)->postJson("/api/v1/tasks/{$assigned}/complete")->assertOk();
        // Phase 08: giving work to someone else needs work.assign (403 permission_denied).
        $this->withHeaders($memberHeaders)->postJson('/api/v1/tasks', ['title' => 'Give to owner', 'priority' => 'low', 'assigned_to' => $owner->uuid])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied')->assertJsonPath('meta.permission', 'work.assign');
        $this->withHeaders($memberHeaders)->postJson('/api/v1/tasks', ['title' => 'Unknown person', 'priority' => 'low', 'assigned_to' => (string) Str::uuid()])
            ->assertUnprocessable()->assertJsonValidationErrors(['assigned_to']);
        $this->withHeaders($memberHeaders)->getJson('/api/v1/practice/members')->assertOk()->assertJsonCount(1, 'data.items');

        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/practice/members')->assertOk()->assertJsonCount(2, 'data.items');
        $this->withHeaders($this->bearer($owner))->getJson('/api/v1/tasks?status=all')->assertOk()->assertJsonPath('data.pagination.total', 2);

        $stranger = $this->practiceOwner();
        $this->withHeaders($this->bearer($stranger))->getJson("/api/v1/tasks/{$ownTask}")->assertNotFound();
        $this->withHeaders($this->bearer($stranger))->deleteJson("/api/v1/tasks/{$ownTask}")->assertNotFound();
        $this->withHeaders($this->bearer($this->makeUser(PlatformRole::Client)))->getJson('/api/v1/tasks')->assertForbidden();
    }

    public function test_dashboard_tasks_widget_uses_real_tasks(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);
        $this->addTask($headers, ['title' => 'Overdue', 'due_date' => '2026-12-01', 'priority' => 'urgent']);
        $this->addTask($headers, ['title' => 'Today', 'due_date' => '2026-12-08']);
        $done = $this->addTask($headers, ['title' => 'Done', 'due_date' => '2026-12-08']);
        $this->withHeaders($headers)->postJson("/api/v1/tasks/{$done}/complete")->assertOk();

        $widget = $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk()->json('data.widgets.tasks');
        $this->assertSame('ready', $widget['status']);
        $this->assertSame(['open' => 2, 'due_today' => 1, 'overdue' => 1, 'urgent' => 1], array_intersect_key($widget['data'], array_flip(['open', 'due_today', 'overdue', 'urgent'])));
        $this->assertSame(['Overdue', 'Today'], array_column($widget['data']['items'], 'title'));
        $this->assertTrue($widget['data']['items'][0]['overdue']);
    }
}

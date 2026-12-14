<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\ContentReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 moderation queue: derived / set priority, assignment, filters with counts, moderator activity. */
class ModerationQueueTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, DocumentTestHelpers, HearingTestHelpers, MessagingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow('2026-12-15 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(User $user, bool $reauth = true): static
    {
        $this->bearer($user);

        return $this->asAdmin($user, reauth: $reauth);
    }

    /** Two reports: one about a confidential post (urgent), one spam (low). @return array{0: string, 1: string} */
    private function twoReports(): array
    {
        $author = $this->practiceOwner();
        $reader = $this->practiceOwner();
        $first = $this->communityPost($author)->json('data.uuid');
        $second = $this->communityPost($author, ['title' => 'Second question about appeals'])->json('data.uuid');
        $this->withHeaders($this->bearer($reader))->postJson('/api/v1/reports', ['type' => 'post', 'id' => $first, 'reason' => 'confidential'])->assertCreated();
        $this->withHeaders($this->bearer($reader))->postJson('/api/v1/reports', ['type' => 'post', 'id' => $second, 'reason' => 'spam'])->assertCreated();

        return [
            ContentReport::query()->where('reason', 'confidential')->value('uuid'),
            ContentReport::query()->where('reason', 'spam')->value('uuid'),
        ];
    }

    public function test_priority_is_derived_from_the_reason_and_can_be_changed(): void
    {
        [$urgent, $spam] = $this->twoReports();
        $owner = $this->ownerAdmin();

        $this->admin($owner)->getJson('/api/v1/admin/moderation/reports?sort=priority')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $urgent)->assertJsonPath('data.items.0.priority', 'urgent')
            ->assertJsonPath('data.items.0.priority_source', 'reason')
            ->assertJsonPath('data.items.1.priority', 'low')
            ->assertJsonPath('data.counts.priority', ['low' => 1, 'urgent' => 1])
            ->assertJsonPath('data.counts.reason', ['confidential' => 1, 'spam' => 1])
            ->assertJsonPath('data.counts.status.open', 2)
            ->assertJsonPath('data.counts.unassigned', 2);

        $this->admin($owner)->patchJson("/api/v1/admin/moderation/reports/{$spam}/priority", ['priority' => 'high', 'reason' => 'Repeated campaign'])
            ->assertOk()->assertJsonPath('data.priority', 'high')->assertJsonPath('data.priority_source', 'moderator');
        $this->admin($owner)->getJson('/api/v1/admin/moderation/reports?priority=high')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.uuid', $spam);
        $this->admin($owner)->patchJson("/api/v1/admin/moderation/reports/{$spam}/priority", ['priority' => 'whenever'])->assertUnprocessable();

        $entry = AdminAuditLog::query()->where('action', 'moderation.report.priority')->sole();
        $this->assertSame(['before' => ['priority' => 'low'], 'after' => ['priority' => 'high']], $entry->changes);
    }

    public function test_reports_are_assigned_to_moderators_and_filtered_by_assignee(): void
    {
        [$urgent, $spam] = $this->twoReports();
        $owner = $this->ownerAdmin();
        $moderator = $this->adminWith('community_moderator');
        $viewer = $this->adminWith(['moderation.view']);
        $support = $this->adminWith('support_admin');

        $this->admin($owner)->getJson('/api/v1/admin/moderation/moderators')->assertOk()
            ->assertJsonFragment(['uuid' => $moderator->uuid])->assertJsonMissing(['uuid' => $viewer->uuid])->assertJsonMissing(['uuid' => $support->uuid]);

        // Only active admins who may act on reports can be assigned.
        $this->admin($owner)->postJson("/api/v1/admin/moderation/reports/{$urgent}/assign", ['moderator' => $viewer->uuid])
            ->assertUnprocessable()->assertJsonPath('code', 'not_a_moderator');
        $this->admin($owner)->postJson("/api/v1/admin/moderation/reports/{$urgent}/assign", ['moderator' => $this->practiceOwner()->uuid])
            ->assertUnprocessable();
        $this->admin($owner)->postJson("/api/v1/admin/moderation/reports/{$urgent}/assign", ['moderator' => $moderator->uuid])
            ->assertOk()->assertJsonPath('data.assigned_to.uuid', $moderator->uuid);

        $this->admin($moderator)->getJson('/api/v1/admin/moderation/reports?assignee=me')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.uuid', $urgent)
            ->assertJsonPath('data.items.0.assigned_to.name', $moderator->name)
            ->assertJsonPath('data.counts.assigned_to_me', 1)->assertJsonPath('data.counts.unassigned', 1);
        $this->admin($moderator)->getJson('/api/v1/admin/moderation/reports?assignee=unassigned')->assertOk()
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.uuid', $spam);
        $this->admin($moderator)->getJson('/api/v1/admin/moderation/reports?assignee=nobody')->assertUnprocessable();
        $this->admin($owner)->getJson('/api/v1/admin/moderation/moderators')->assertOk()
            ->assertJsonFragment(['uuid' => $moderator->uuid, 'name' => $moderator->name, 'open_assigned' => 1]);

        // Clear the assignment; a viewer cannot assign; a handled report is not in the open queue any more.
        $this->admin($viewer)->postJson("/api/v1/admin/moderation/reports/{$urgent}/assign", ['moderator' => null])
            ->assertForbidden()->assertJsonPath('meta.permission', 'moderation.edit');
        $this->admin($moderator)->postJson("/api/v1/admin/moderation/reports/{$urgent}/assign", ['moderator' => null])
            ->assertOk()->assertJsonPath('data.assigned_to', null);
        $this->admin($owner)->postJson("/api/v1/admin/moderation/reports/{$spam}/action", ['action' => 'dismiss', 'reason' => 'Not spam'])->assertOk();
        $this->admin($owner)->postJson("/api/v1/admin/moderation/reports/{$spam}/assign", ['moderator' => $moderator->uuid])->assertNotFound();
        $this->assertSame(2, AdminAuditLog::query()->where('action', 'moderation.report.assigned')->count());
    }

    public function test_moderator_activity_counts_actions_per_moderator_over_a_range(): void
    {
        [$urgent, $spam] = $this->twoReports();
        $owner = $this->ownerAdmin();
        $moderator = $this->adminWith('community_moderator');
        $target = $this->practiceOwner();

        $this->admin($moderator)->postJson("/api/v1/admin/moderation/reports/{$urgent}/action", ['action' => 'remove_content', 'reason' => 'Client details'])->assertOk();
        $this->admin($moderator)->postJson("/api/v1/admin/moderation/users/{$target->uuid}/action", ['action' => 'warn', 'reason' => 'Keep it civil'])->assertOk();
        $this->admin($owner)->postJson("/api/v1/admin/moderation/reports/{$spam}/action", ['action' => 'dismiss', 'reason' => 'Fine'])->assertOk();

        $response = $this->admin($owner)->getJson('/api/v1/admin/moderation/activity?from=2026-12-01&to=2026-12-15')->assertOk()
            ->assertJsonPath('data.totals', ['dismiss_report' => 1, 'remove_content' => 1, 'warn' => 1])
            ->assertJsonPath('data.items.0.moderator.uuid', $moderator->uuid)
            ->assertJsonPath('data.items.0.total', 2)
            ->assertJsonPath('data.items.0.by_action', ['remove_content' => 1, 'warn' => 1]);
        $this->assertArrayNotHasKey('email', $response->json('data.items.0.moderator'));

        // Outside the range nothing is counted; long or reversed ranges are refused.
        $this->admin($owner)->getJson('/api/v1/admin/moderation/activity?from=2026-11-01&to=2026-11-30')->assertOk()->assertJsonPath('data.items', []);
        $this->admin($owner)->getJson('/api/v1/admin/moderation/activity?from=2024-01-01&to=2026-12-15')->assertUnprocessable()->assertJsonPath('code', 'range_too_long');
        $this->admin($owner)->getJson('/api/v1/admin/moderation/activity?from=2026-12-15&to=2026-12-01')->assertUnprocessable();
    }

    public function test_permissions_web_only_and_no_private_conversation(): void
    {
        [$urgent] = $this->twoReports();
        $support = $this->adminWith('support_admin');
        $this->admin($support)->getJson('/api/v1/admin/moderation/activity')->assertForbidden()->assertJsonPath('meta.permission', 'moderation.view');
        $this->admin($support)->patchJson("/api/v1/admin/moderation/reports/{$urgent}/priority", ['priority' => 'low'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'moderation.edit');

        // An advocate who holds moderation rights never gets them through an app token.
        $advocateAdmin = $this->practiceOwner();
        $this->adminWith('community_moderator', $advocateAdmin);
        $this->withHeaders($this->bearer($advocateAdmin))->getJson('/api/v1/admin/moderation/moderators')
            ->assertForbidden()->assertJsonPath('code', 'admin_web_only');

        // Assignment never opens anything beyond the report.
        $this->admin($this->ownerAdmin())->getJson('/api/v1/admin/moderation/reports/'.$urgent)->assertOk()
            ->assertJsonPath('data.priority', 'urgent')->assertJsonMissingPath('data.conversation')->assertJsonMissingPath('data.messages');
    }
}

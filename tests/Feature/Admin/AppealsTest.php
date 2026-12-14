<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\ContentReport;
use App\Models\ModerationAction;
use App\Models\ModerationAppeal;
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

/** Phase 16 appeals: only one's own restriction or removed content, one open appeal per subject, decisions and their effect. */
class AppealsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, DocumentTestHelpers, HearingTestHelpers, MessagingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
        $this->freezeNow('2026-12-15 10:00');
        $this->owner = $this->ownerAdmin();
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

    private function as(User $user): static
    {
        return $this->withHeaders($this->bearer($user));
    }

    private function restrict(User $user, string $kind = 'community'): string
    {
        return $this->admin($this->owner)->postJson("/api/v1/admin/moderation/users/{$user->uuid}/action",
            ['action' => 'restrict', 'kind' => $kind, 'days' => 7, 'reason' => 'Repeated spam'])->assertOk()->json('data.restrictions.0.uuid');
    }

    /** A post by $author removed through a report; returns [post uuid, remove action uuid]. */
    private function removedPost(User $author): array
    {
        $post = $this->communityPost($author)->assertCreated()->json('data.uuid');
        $this->as($this->practiceOwner())->postJson('/api/v1/reports', ['type' => 'post', 'id' => $post, 'reason' => 'confidential'])->assertCreated();
        $report = ContentReport::query()->latest('id')->value('uuid');
        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/reports/{$report}/action", ['action' => 'remove_content', 'reason' => 'Client details'])->assertOk();

        return [$post, ModerationAction::query()->where('action', 'remove_content')->where('subject_uuid', $post)->value('uuid')];
    }

    public function test_an_overturned_appeal_lifts_the_restriction_and_tells_the_appellant(): void
    {
        $advocate = $this->practiceOwner();
        $restriction = $this->restrict($advocate);
        $this->communityPost($advocate)->assertForbidden()->assertJsonPath('code', 'restricted');

        $this->as($advocate)->getJson('/api/v1/appeals/appealable')->assertOk()
            ->assertJsonPath('data.restrictions.0.uuid', $restriction)->assertJsonPath('data.restrictions.0.open_appeal', null);
        $this->as($advocate)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction, 'statement' => 'short'])
            ->assertUnprocessable()->assertJsonValidationErrors(['statement'], 'errors');
        $appeal = $this->as($advocate)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction,
            'statement' => 'Those posts were genuine questions, not advertising.'])->assertCreated()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.restriction_kind', 'community')->json('data.uuid');
        $this->as($advocate)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction,
            'statement' => 'Appealing the same decision twice.'])->assertStatus(409)->assertJsonPath('code', 'appeal_duplicate');
        $this->as($advocate)->getJson('/api/v1/appeals/appealable')->assertOk()->assertJsonPath('data.restrictions.0.open_appeal', $appeal);

        $this->admin($this->owner)->getJson('/api/v1/admin/moderation/appeals')->assertOk()
            ->assertJsonPath('data.items.0.uuid', $appeal)->assertJsonPath('data.items.0.subject.kind', 'community')
            ->assertJsonPath('data.items.0.appellant.uuid', $advocate->uuid)->assertJsonPath('data.counts', ['pending' => 1])
            ->assertJsonMissingPath('data.items.0.appellant.email');

        // Viewers cannot decide; a reason is required.
        $viewer = $this->adminWith(['moderation.view']);
        $this->admin($viewer)->getJson("/api/v1/admin/moderation/appeals/{$appeal}")->assertOk();
        $this->admin($viewer)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'overturned', 'reason' => 'Agreed'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'moderation.edit');
        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'overturned'])
            ->assertUnprocessable();

        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'overturned', 'reason' => 'The posts were questions.'])
            ->assertOk()->assertJsonPath('data.status', 'overturned')->assertJsonPath('data.subject.active', false);
        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'upheld', 'reason' => 'Again'])
            ->assertStatus(409)->assertJsonPath('code', 'appeal_closed');

        $this->communityPost($advocate)->assertCreated();
        $this->assertSame(1, ModerationAction::query()->where('action', 'lift_restriction')->count());
        $this->assertSame(1, ModerationAction::query()->where('action', 'appeal_overturned')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'moderation.appeal.overturned')->where('target_uuid', $appeal)->count());
        $notice = $advocate->notifications()->get()->first(fn ($n) => $n->data['kind'] === 'appeals.overturned');
        $this->assertSame('appeals.overturned', $notice->data['kind']);
        $this->assertSame(['type' => 'appeal', 'appeal' => $appeal], $notice->data['link']);
        $this->as($advocate)->getJson('/api/v1/appeals')->assertOk()
            ->assertJsonPath('data.items.0.status', 'overturned')->assertJsonPath('data.items.0.decision_reason', 'The posts were questions.')
            ->assertJsonMissingPath('data.items.0.decided_by');
    }

    public function test_an_upheld_appeal_keeps_removed_content_and_the_moderator_sees_only_the_report_snapshot(): void
    {
        $author = $this->practiceOwner();
        [$post, $action] = $this->removedPost($author);

        $this->as($author)->getJson('/api/v1/appeals/appealable')->assertOk()
            ->assertJsonPath('data.removals.0.uuid', $action)->assertJsonPath('data.removals.0.title', 'Limitation for recovery suits');
        $appeal = $this->as($author)->postJson('/api/v1/appeals', ['subject_type' => 'action', 'subject' => $action,
            'statement' => 'There were no client details in my post.'])->assertCreated()->assertJsonPath('data.content_type', 'post')->json('data.uuid');

        $this->admin($this->owner)->getJson("/api/v1/admin/moderation/appeals/{$appeal}")->assertOk()
            ->assertJsonPath('data.subject.content_type', 'post')->assertJsonPath('data.subject.content_state', 'removed')
            ->assertJsonPath('data.subject.report.snapshot.title', 'Limitation for recovery suits')
            ->assertJsonPath('data.earlier_appeals', 0);
        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'upheld', 'reason' => 'The post named a client.'])
            ->assertOk()->assertJsonPath('data.status', 'upheld');

        $this->as($this->practiceOwner())->getJson("/api/v1/community/posts/{$post}")->assertNotFound();
        $this->assertContains('appeals.upheld', $author->notifications()->get()->pluck('data.kind')->all());
        $this->assertSame(1, ModerationAction::query()->where('action', 'appeal_upheld')->count());

        // Overturning a later appeal restores the post.
        $again = $this->as($author)->postJson('/api/v1/appeals', ['subject_type' => 'action', 'subject' => $action,
            'statement' => 'Please look again: the name was a judgment title.'])->assertCreated()->json('data.uuid');
        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/appeals/{$again}/decide", ['decision' => 'overturned', 'reason' => 'A judgment title.'])->assertOk();
        $this->as($this->practiceOwner())->getJson("/api/v1/community/posts/{$post}")->assertOk();
        $this->as($author)->postJson('/api/v1/appeals', ['subject_type' => 'action', 'subject' => $action, 'statement' => 'Nothing left to appeal here.'])
            ->assertUnprocessable()->assertJsonPath('code', 'appeal_not_available');
    }

    public function test_appeals_are_only_for_ones_own_decisions(): void
    {
        $victim = $this->practiceOwner();
        $other = $this->practiceOwner();
        [, $action] = $this->removedPost($victim);
        $restriction = $this->restrict($victim);

        // Someone else's restriction or removal: 404, never "exists".
        $this->as($other)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction, 'statement' => 'Not mine but trying anyway.'])->assertNotFound();
        $this->as($other)->postJson('/api/v1/appeals', ['subject_type' => 'action', 'subject' => $action, 'statement' => 'Not mine but trying anyway.'])->assertNotFound();
        $this->as($other)->getJson('/api/v1/appeals/appealable')->assertOk()->assertJsonPath('data.restrictions', [])->assertJsonPath('data.removals', []);

        $appeal = $this->as($victim)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction, 'statement' => 'I would like a review.'])
            ->assertCreated()->json('data.uuid');
        $this->as($other)->postJson("/api/v1/appeals/{$appeal}/withdraw")->assertNotFound();
        $this->as($other)->getJson('/api/v1/appeals')->assertOk()->assertJsonPath('data.items', []);
        // The moderator's own decisions on others (e.g. a warning) are not appealable as content.
        $this->as($victim)->postJson('/api/v1/appeals', ['subject_type' => 'action', 'subject' => ModerationAction::query()->where('action', 'restrict')->value('uuid'),
            'statement' => 'A restriction is appealed as a restriction.'])->assertNotFound();

        // Withdrawing frees the subject for a new appeal; a withdrawn appeal cannot be decided.
        $this->as($victim)->postJson("/api/v1/appeals/{$appeal}/withdraw")->assertOk()->assertJsonPath('data.status', 'withdrawn');
        $this->as($victim)->postJson("/api/v1/appeals/{$appeal}/withdraw")->assertStatus(409);
        $this->admin($this->owner)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'upheld', 'reason' => 'Too late'])->assertStatus(409);
        $this->as($victim)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction, 'statement' => 'Second, fuller statement.'])->assertCreated();

        // Admin console only on the web; advocates cannot reach it.
        $this->as($victim)->getJson('/api/v1/admin/moderation/appeals')->assertForbidden();
    }

    public function test_clients_appeal_too_and_appeals_are_rate_limited(): void
    {
        config(['legalworkspace.community_admin.appeals_per_day' => 1]);
        $advocate = $this->practiceOwner();
        $client = $this->portalUser($this->clientOf($advocate));
        $messaging = $this->restrict($client, 'messaging');
        $community = $this->restrict($client);

        $this->as($client)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $messaging, 'statement' => 'I only wrote to my advocate.'])
            ->assertCreated()->assertJsonPath('data.restriction_kind', 'messaging');
        $this->as($client)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $community, 'statement' => 'Another one the same day.'])
            ->assertStatus(429)->assertJsonPath('code', 'appeal_rate_limited');
        $this->assertSame(1, ModerationAppeal::query()->count());
    }

    public function test_an_admin_cannot_decide_their_own_appeal(): void
    {
        $advocate = $this->practiceOwner(['password' => $this->strongPassword()]);
        $this->adminWith('community_moderator', $advocate);
        $restriction = $this->restrict($advocate);
        $appeal = $this->as($advocate)->postJson('/api/v1/appeals', ['subject_type' => 'restriction', 'subject' => $restriction, 'statement' => 'Please review my case.'])
            ->assertCreated()->json('data.uuid');

        $this->admin($advocate)->postJson("/api/v1/admin/moderation/appeals/{$appeal}/decide", ['decision' => 'overturned', 'reason' => 'Self review'])
            ->assertUnprocessable()->assertJsonPath('code', 'own_appeal');
        $this->assertTrue(ModerationAppeal::query()->where('uuid', $appeal)->sole()->isPending());
    }
}

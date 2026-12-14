<?php

namespace Tests\Feature\Community;

use App\Enums\UserStatus;
use App\Models\ContentReport;
use App\Models\ModerationAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 14 reports and Super Admin moderation: reports with snapshots, no access to private
 * conversations, removal, warnings, restrictions, suspension and its expiry, guidelines,
 * categories and the audit trail.
 */
class ModerationTest extends TestCase
{
    use AuthTestHelpers, DocumentTestHelpers, HearingTestHelpers, MessagingTestHelpers, PracticeTestHelpers, RefreshDatabase;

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

    private function report(User $reporter, string $type, string $id, string $reason = 'spam'): TestResponse
    {
        return $this->withHeaders($this->bearer($reporter))->postJson('/api/v1/reports', ['type' => $type, 'id' => $id, 'reason' => $reason]);
    }

    public function test_reporting_a_post_and_removing_it(): void
    {
        $author = $this->practiceOwner();
        $reader = $this->practiceOwner();
        $admin = $this->moderator();
        $post = $this->communityPost($author)->json('data.uuid');

        $this->report($author, 'post', $post)->assertUnprocessable()->assertJsonPath('code', 'report_own_content');
        $this->report($reader, 'post', $post)->assertCreated();
        $this->report($reader, 'post', $post)->assertStatus(409);

        // Only moderators see reports.
        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/admin/moderation/reports')->assertForbidden();
        $report = $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/moderation/reports')->assertOk()
            ->assertJsonPath('data.items.0.snapshot.title', 'Limitation for recovery suits')->json('data.items.0.uuid');

        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/reports/{$report}/action", ['action' => 'remove_content', 'reason' => 'Off-topic advertising'])
            ->assertOk()->assertJsonPath('data.status', 'actioned');
        $this->withHeaders($this->bearer($reader))->getJson("/api/v1/community/posts/{$post}")->assertNotFound();
        $this->withHeaders($this->bearer($author))->getJson("/api/v1/community/posts/{$post}")->assertOk()
            ->assertJsonPath('data.status', 'removed')->assertJsonPath('data.removed_reason', 'Off-topic advertising');
        $this->assertSame(1, ModerationAction::query()->where('action', 'remove_content')->count());

        // Restored by a moderator, audited.
        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/posts/{$post}", ['removed' => false, 'reason' => 'Appeal accepted'])->assertOk();
        $this->withHeaders($this->bearer($reader))->getJson("/api/v1/community/posts/{$post}")->assertOk();
    }

    public function test_a_reported_message_keeps_only_its_own_snapshot(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $admin = $this->moderator();
        $conversation = $this->directWith($advocate, $clientUser);
        $this->say($advocate, $conversation, 'Earlier private advice')->assertCreated();
        $abusive = $this->say($advocate, $conversation, 'Offensive words')->json('data.uuid');

        $this->report($clientUser, 'message', $abusive, 'harassment')->assertCreated();
        $this->report($this->practiceOwner(), 'message', $abusive)->assertNotFound();

        $report = ContentReport::query()->firstOrFail();
        $this->assertSame('Offensive words', $report->snapshot['text']);
        $this->assertStringNotContainsString('Earlier private advice', json_encode($report->snapshot));

        // A moderator cannot open the conversation itself.
        $this->withHeaders($this->bearer($admin))->getJson("/api/v1/chat/conversations/{$conversation}/messages")->assertForbidden();

        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/reports/{$report->uuid}/action", ['action' => 'remove_content', 'reason' => 'Harassment'])->assertOk();
        $items = $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/chat/conversations/{$conversation}/messages")->json('data.items');
        $this->assertTrue(collect($items)->firstWhere('uuid', $abusive)['deleted']);
        $this->assertFalse(collect($items)->firstWhere('body', 'Earlier private advice')['deleted']);
    }

    public function test_warning_restriction_and_its_end(): void
    {
        $author = $this->practiceOwner();
        $admin = $this->moderator();

        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/users/{$author->uuid}/action", ['action' => 'warn', 'reason' => 'Please keep it civil'])
            ->assertOk()->assertJsonPath('data.warnings', 1);
        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/users/{$author->uuid}/action",
            ['action' => 'restrict', 'kind' => 'community', 'days' => 3, 'reason' => 'Repeated spam'])->assertOk();

        $this->communityPost($author)->assertForbidden()->assertJsonPath('code', 'restricted')->assertJsonPath('meta.restriction', 'community');
        $this->withHeaders($this->bearer($author))->getJson('/api/v1/community/posts')->assertOk();

        Carbon::setTestNow(now()->addDays(4));
        $this->artisan('legalworkspace:expire-restrictions')->assertSuccessful();
        $this->communityPost($author)->assertCreated();
    }

    public function test_suspension_signs_out_and_lifting_restores_the_account(): void
    {
        $user = $this->practiceOwner();
        $admin = $this->moderator();
        $headers = $this->bearer($user);

        $record = $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/users/{$user->uuid}/action",
            ['action' => 'suspend', 'days' => 7, 'reason' => 'Serious abuse'])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertSame(UserStatus::Suspended, $user->refresh()->status);
        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $restriction = $record->json('data.restrictions.0.uuid');
        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/restrictions/{$restriction}/lift", ['reason' => 'Reviewed on appeal'])
            ->assertOk()->assertJsonPath('data.status', 'active');

        // A Super Admin cannot be moderated.
        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/users/{$admin->uuid}/action", ['action' => 'warn', 'reason' => 'Test'])
            ->assertUnprocessable();
    }

    public function test_guidelines_categories_and_history(): void
    {
        $admin = $this->moderator();
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($admin))->putJson('/api/v1/admin/moderation/guidelines', ['guidelines_en' => 'Be respectful.', 'guidelines_hi' => 'सम्मानपूर्ण रहें।'])
            ->assertOk()->assertJsonPath('data.version', 1);
        $this->withHeaders($this->bearer($advocate) + ['Accept-Language' => 'hi'])->getJson('/api/v1/community')->assertJsonPath('data.guidelines.text', 'सम्मानपूर्ण रहें।');

        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/moderation/categories', ['name_en' => 'Labour Law', 'name_hi' => 'श्रम कानून'])->assertOk();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/community')->assertJsonCount(8, 'data.categories');
        $category = collect($this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/moderation/categories')->json('data.items'))->firstWhere('slug', 'labour-law');
        $this->withHeaders($this->bearer($admin))->patchJson("/api/v1/admin/moderation/categories/{$category['uuid']}", ['is_active' => false])->assertOk();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/community')->assertJsonCount(7, 'data.categories');

        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/moderation/history')->assertOk()->assertJsonCount(3, 'data.items');
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/moderation')->assertOk()->assertJsonPath('data.open_reports', 0);
    }

    public function test_closing_a_reported_group(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceOwner();
        $admin = $this->moderator();
        $group = $this->group($owner, ['join_approval' => false]);
        $this->withHeaders($this->bearer($member))->postJson("/api/v1/chat/groups/{$group}/join")->assertOk();
        $this->report($member, 'group', $group, 'inappropriate')->assertCreated();
        $report = ContentReport::query()->firstOrFail();
        $this->assertSame('Bar discussions', $report->snapshot['name']);

        $this->withHeaders($this->bearer($admin))->postJson("/api/v1/admin/moderation/reports/{$report->uuid}/action", ['action' => 'remove_content', 'reason' => 'Closed'])->assertOk();
        $this->say($owner, $group, 'Still here?')->assertStatus(423);
    }
}

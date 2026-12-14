<?php

namespace Tests\Feature\Community;

use App\Models\CommunityCategory;
use App\Services\Notifications\NotificationLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\MessagingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 14 community: advocates only, confidentiality guard, posts with files, comments and replies,
 * likes, bookmarks, follows, accepted answers, filters, search and trending.
 */
class CommunityTest extends TestCase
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

    public function test_default_categories_exist_in_both_languages(): void
    {
        $this->assertSame(['civil-law', 'criminal-law', 'family-law', 'corporate-law', 'property-law', 'taxation', 'constitutional-law'],
            CommunityCategory::query()->orderBy('position')->pluck('slug')->all());
        $this->withHeaders($this->bearer($this->practiceOwner()) + ['Accept-Language' => 'hi'])->getJson('/api/v1/community')->assertOk()
            ->assertJsonPath('data.categories.0.slug', 'civil-law')
            ->assertJsonPath('data.categories.0.name', CommunityCategory::query()->where('slug', 'civil-law')->value('name_hi'));
    }

    public function test_clients_cannot_use_the_community(): void
    {
        $advocate = $this->practiceOwner();
        $clientUser = $this->portalUser($this->clientOf($advocate));
        $this->withHeaders($this->bearer($clientUser))->getJson('/api/v1/community/posts')->assertForbidden();
    }

    public function test_client_identifying_details_are_refused(): void
    {
        $author = $this->practiceOwner();
        $this->communityPost($author, ['body' => 'My client (CNR MHAU010012342019) wants to know about appeal timelines.'])
            ->assertUnprocessable()->assertJsonPath('code', 'community_confidential')->assertJsonPath('meta.found', 'cnr');
        $this->communityPost($author, ['body' => 'Call me on +91 98765 43210 to discuss this bail matter.'])
            ->assertUnprocessable()->assertJsonPath('meta.found', 'phone');
        $this->communityPost($author, ['body' => 'Write to someone@example.com for the full order copy please.'])
            ->assertUnprocessable()->assertJsonPath('meta.found', 'email');
        $this->communityPost($author, ['no_client_details' => false])->assertUnprocessable()->assertJsonValidationErrors('no_client_details');
        $this->communityPost($author)->assertCreated();
    }

    public function test_posts_comments_likes_bookmarks_and_accepted_answer(): void
    {
        $author = $this->practiceOwner(['name' => 'Asha Verma']);
        $helper = $this->practiceOwner(['name' => 'Vikram Rao']);
        $post = $this->communityPost($author)->assertCreated()->assertJsonPath('data.mine', true)->json('data.uuid');

        $comment = $this->withHeaders($this->bearer($helper))->postJson("/api/v1/community/posts/{$post}/comments", ['body' => 'Three years under Article 55 of the Limitation Act.'])
            ->assertCreated()->json('data.uuid');
        $this->withHeaders($this->bearer($author))->postJson("/api/v1/community/posts/{$post}/comments", ['body' => 'Thank you, that helps.', 'parent' => $comment])
            ->assertCreated()->assertJsonPath('data.parent', $comment);
        $this->assertSame(1, $author->notifications()->count(), 'the author is told about the comment');
        $this->assertSame(1, $helper->notifications()->count(), 'the commenter is told about the reply');

        $this->withHeaders($this->bearer($helper))->postJson("/api/v1/community/posts/{$post}/like")->assertOk()->assertJsonPath('data.count', 1);
        $this->withHeaders($this->bearer($helper))->postJson("/api/v1/community/posts/{$post}/like")->assertOk()->assertJsonPath('data.count', 1);
        $this->withHeaders($this->bearer($helper))->postJson("/api/v1/community/posts/{$post}/bookmark")->assertOk();
        $this->withHeaders($this->bearer($helper))->getJson('/api/v1/community/posts?scope=bookmarked')->assertJsonPath('data.items.0.uuid', $post)
            ->assertJsonPath('data.items.0.liked', true);

        $this->withHeaders($this->bearer($helper))->postJson("/api/v1/community/posts/{$post}/accept", ['comment' => $comment])->assertForbidden();
        $this->withHeaders($this->bearer($author))->postJson("/api/v1/community/posts/{$post}/accept", ['comment' => $comment])->assertOk()
            ->assertJsonPath('data.answered', true)->assertJsonPath('data.accepted_comment', $comment);

        $this->withHeaders($this->bearer($author))->getJson("/api/v1/community/posts/{$post}/comments")->assertOk()->assertJsonCount(2, 'data.items');
    }

    public function test_only_the_author_edits_or_deletes(): void
    {
        $author = $this->practiceOwner();
        $other = $this->practiceOwner();
        $post = $this->communityPost($author)->json('data.uuid');

        $this->withHeaders($this->bearer($other))->patchJson("/api/v1/community/posts/{$post}", ['title' => 'Hijacked title', 'no_client_details' => true])->assertForbidden();
        $this->withHeaders($this->bearer($author))->patchJson("/api/v1/community/posts/{$post}", ['title' => 'Limitation for money suits', 'no_client_details' => true])
            ->assertOk()->assertJsonPath('data.edited', true);
        $this->withHeaders($this->bearer($other))->deleteJson("/api/v1/community/posts/{$post}")->assertForbidden();
        $this->withHeaders($this->bearer($author))->deleteJson("/api/v1/community/posts/{$post}")->assertOk();
        $this->withHeaders($this->bearer($other))->getJson("/api/v1/community/posts/{$post}")->assertNotFound();
    }

    public function test_in_app_notifications_carry_a_link_to_the_item_and_no_text(): void
    {
        $author = $this->practiceOwner();
        $reader = $this->practiceOwner(['name' => 'Ravi Kumar']);
        $post = $this->communityPost($author)->json('data.uuid');
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($reader))->postJson("/api/v1/community/posts/{$post}/comments", ['body' => 'Three years from the date of dishonour.'])
            ->assertCreated();
        $this->app['auth']->forgetGuards();

        $item = $this->withHeaders($this->bearer($author))->getJson('/api/v1/account/notifications')->assertOk()->json('data.0');
        $this->assertSame('community.comment', $item['kind']);
        $this->assertSame(['type' => 'post', 'post' => $post], $item['link']);

        // Only identifier-like hints are kept: free text never reaches the stored link.
        $this->assertSame([], NotificationLink::from(['post' => 'abc']));
        $this->assertSame(['type' => 'case', 'case' => 'x-1'],
            NotificationLink::from(['type' => 'case', 'case' => 'x-1', 'title' => 'Sharma v. State', 'Bad Key' => 'v']));
    }

    public function test_filters_search_following_and_trending(): void
    {
        $a = $this->practiceOwner(['name' => 'Asha Verma']);
        $b = $this->practiceOwner();
        $reader = $this->practiceOwner();
        $civil = $this->communityPost($a)->json('data.uuid');
        $criminal = $this->communityPost($b, ['category' => 'criminal-law', 'kind' => 'discussion', 'title' => 'Anticipatory bail practice',
            'body' => 'How are sessions courts treating anticipatory bail applications after the new code?'])->json('data.uuid');

        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/community/posts?category=criminal-law')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.uuid', $criminal);
        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/community/posts?q=limitation')->assertJsonPath('data.items.0.uuid', $civil);
        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/community/posts?kind=question')->assertJsonCount(1, 'data.items');

        $this->withHeaders($this->bearer($reader))->postJson("/api/v1/community/advocates/{$a->uuid}/follow")->assertOk()
            ->assertJsonPath('data.followed_by_me', true)->assertJsonPath('data.followers', 1);
        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/community/posts?scope=following')->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.uuid', $civil);

        $this->withHeaders($this->bearer($reader))->postJson("/api/v1/community/posts/{$criminal}/like")->assertOk();
        $this->withHeaders($this->bearer($reader))->getJson('/api/v1/community/posts?sort=trending')->assertJsonPath('data.items.0.uuid', $criminal);
    }

    public function test_post_files_are_private_and_validated(): void
    {
        $author = $this->practiceOwner();
        $response = $this->withHeaders($this->bearer($author))->post('/api/v1/community/posts', [
            'category' => 'civil-law', 'kind' => 'knowledge', 'title' => 'Checklist for filing a suit',
            'body' => 'A short checklist I use before filing any civil suit in the district court.',
            'no_client_details' => true, 'files' => [$this->pdfFile('checklist.pdf')],
        ], ['Accept' => 'application/json'])->assertCreated();
        $file = $response->json('data.attachments.0.uuid');
        $this->withHeaders($this->bearer($this->practiceOwner()))->get("/api/v1/community/files/{$file}")->assertOk();
        $clientUser = $this->portalUser($this->clientOf($author));
        $this->withHeaders($this->bearer($clientUser))->getJson("/api/v1/community/files/{$file}")->assertForbidden();

        $this->withHeaders($this->bearer($author))->post('/api/v1/community/posts', [
            'category' => 'civil-law', 'kind' => 'knowledge', 'title' => 'A voice note', 'body' => 'Voice notes are not allowed in posts.',
            'no_client_details' => true, 'files' => [$this->audioFile()],
        ], ['Accept' => 'application/json'])->assertUnprocessable();
    }
}

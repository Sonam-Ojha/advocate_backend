<?php

namespace Tests\Feature\Admin;

use App\Models\CmsPageVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ContentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16 group C (D10): versioned CMS pages, publishing rules and the public read endpoint. */
class CmsPagesTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, ContentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** @param  array<string, mixed>  $overrides */
    private function saveDraft(string $key, array $overrides = []): string
    {
        return (string) $this->asAdmin($this->owner())->putJson("/api/v1/admin/cms/pages/{$key}/draft", [
            'title_en' => 'Frequently asked questions',
            'title_hi' => 'अक्सर पूछे जाने वाले प्रश्न',
            'body_en' => "## Accounts\nHow do I sign in?",
            'body_hi' => "## खाते\nमैं साइन इन कैसे करूँ?",
            'change_note' => 'First version',
            ...$overrides,
        ])->assertSuccessful()->assertJsonPath('data.status', 'draft')->json('data.uuid');
    }

    public function test_drafts_are_never_public_and_publishing_makes_a_page_available_in_both_languages(): void
    {
        $draft = $this->saveDraft('faq');
        $this->assertSame(1, $this->audited('cms.draft_create'));
        // Editing keeps the same draft.
        $this->assertSame($draft, $this->saveDraft('faq', ['body_en' => "## Accounts\nUse your email."]));
        $this->assertSame(1, CmsPageVersion::query()->count());

        $this->getJson('/api/v1/pages/faq')->assertNotFound();
        $this->getJson('/api/v1/pages')->assertOk()->assertJsonCount(0, 'data.items');
        $this->asAdmin($this->owner())->getJson('/api/v1/admin/cms/pages/faq/preview')->assertOk()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.locales.hi.title', 'अक्सर पूछे जाने वाले प्रश्न');

        $this->asAdmin($this->owner())->postJson('/api/v1/admin/cms/pages/faq/publish')->assertOk()->assertJsonPath('data.version', 1);
        $this->assertSame(1, $this->audited('cms.publish'));

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $public = $this->getJson('/api/v1/pages/faq?locale=en')->assertOk()
            ->assertJsonPath('data.title', 'Frequently asked questions')
            ->assertJsonPath('data.body', "## Accounts\nUse your email.")
            ->assertJsonMissingPath('data.created_by');
        $this->assertStringContainsString('public', (string) $public->headers->get('Cache-Control'));
        $this->assertNotEmpty($public->headers->get('ETag'));
        $this->getJson('/api/v1/pages/faq?locale=hi')->assertOk()
            ->assertJsonPath('data.title', 'अक्सर पूछे जाने वाले प्रश्न')->assertJsonPath('data.content_locale', 'hi');
        $this->getJson('/api/v1/pages/faq', ['X-Locale' => 'hi'])->assertOk()->assertJsonPath('data.content_locale', 'hi');
        $this->getJson('/api/v1/pages/faq?locale=fr')->assertUnprocessable();
        $this->getJson('/api/v1/pages/community-guidelines')->assertNotFound();
        $this->getJson('/api/v1/pages')->assertOk()->assertJsonCount(1, 'data.items')->assertJsonPath('data.items.0.key', 'faq')
            ->assertJsonMissingPath('data.items.0.body');

        // A new draft does not change the public page until it is published; the old version is archived then.
        $this->saveDraft('faq', ['body_en' => 'Version two', 'body_hi' => null, 'title_hi' => null]);
        $this->getJson('/api/v1/pages/faq')->assertOk()->assertJsonPath('data.version', 1);
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/cms/pages/faq/publish', ['change_note' => 'Simpler'])->assertOk();
        $this->getJson('/api/v1/pages/faq?locale=hi')->assertOk()->assertJsonPath('data.version', 2)
            ->assertJsonPath('data.body', 'Version two')->assertJsonPath('data.content_locale', 'en');
        $this->assertSame(['archived', 'published'], CmsPageVersion::query()->orderBy('version')->pluck('status')->map->value->all());
    }

    public function test_version_history_copy_and_discard(): void
    {
        $this->saveDraft('help', ['title_en' => 'Help v1']);
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/cms/pages/help/publish')->assertOk();
        $this->saveDraft('help', ['title_en' => 'Help v2']);
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/cms/pages/help/publish')->assertOk();

        $page = $this->asAdmin($this->owner())->getJson('/api/v1/admin/cms/pages/help')->assertOk()
            ->assertJsonPath('data.published.title_en', 'Help v2')->assertJsonPath('data.draft', null)
            ->assertJsonCount(2, 'data.versions')->json('data');
        $v1 = collect($page['versions'])->firstWhere('version', 1)['uuid'];
        $this->asAdmin($this->owner())->getJson("/api/v1/admin/cms/versions/{$v1}")->assertOk()->assertJsonPath('data.title_en', 'Help v1');

        $copy = $this->asAdmin($this->owner())->postJson("/api/v1/admin/cms/versions/{$v1}/copy")->assertCreated()
            ->assertJsonPath('data.version', 3)->assertJsonPath('data.based_on_version', 1)->assertJsonPath('data.title_en', 'Help v1');
        $this->asAdmin($this->owner())->postJson("/api/v1/admin/cms/versions/{$v1}/copy")->assertStatus(409)
            ->assertJsonPath('code', 'cms_draft_exists');
        $this->asAdmin($this->owner())->deleteJson('/api/v1/admin/cms/pages/help/draft')->assertOk();
        $this->assertDatabaseHas('cms_page_versions', ['uuid' => $copy->json('data.uuid'), 'status' => 'archived']);
        $this->asAdmin($this->owner())->deleteJson('/api/v1/admin/cms/pages/help/draft')->assertStatus(409);
        $this->asAdmin($this->owner())->postJson('/api/v1/admin/cms/pages/help/publish')->assertStatus(409)->assertJsonPath('code', 'cms_no_draft');
        $this->getJson('/api/v1/pages/help')->assertOk()->assertJsonPath('data.title', 'Help v2');

        $list = $this->asAdmin($this->owner())->getJson('/api/v1/admin/cms/pages')->assertOk()->json('data.items');
        $this->assertCount(8, $list);
        $this->assertSame(3, collect($list)->firstWhere('key', 'help')['versions']);
        $this->assertTrue(collect($list)->firstWhere('key', 'privacy')['is_policy']);
    }

    public function test_publishing_needs_approve_and_policies_need_reauthentication(): void
    {
        $editor = $this->adminWith(['cms.view', 'cms.edit']);
        $this->asAdmin($editor)->putJson('/api/v1/admin/cms/pages/privacy/draft', [
            'title_en' => 'Privacy policy', 'body_en' => 'We keep your data private.',
        ])->assertCreated();
        $this->asAdmin($editor)->postJson('/api/v1/admin/cms/pages/privacy/publish')->assertForbidden()
            ->assertJsonPath('meta.permission', 'cms.approve');

        $approver = $this->adminWith(['cms.view', 'cms.approve']);
        $this->asAdmin($approver, reauth: false)->postJson('/api/v1/admin/cms/pages/privacy/publish')->assertForbidden()
            ->assertJsonPath('code', 'reauth_required');
        $this->getJson('/api/v1/pages/privacy')->assertNotFound();
        $this->asAdmin($approver)->postJson('/api/v1/admin/cms/pages/privacy/publish')->assertOk();

        // Non-policy pages do not need re-authentication.
        $this->asAdmin($editor)->putJson('/api/v1/admin/cms/pages/about/draft', ['title_en' => 'About', 'body_en' => 'About us.'])->assertCreated();
        $this->asAdmin($approver, reauth: false)->postJson('/api/v1/admin/cms/pages/about/publish')->assertOk();

        $this->asAdmin($this->adminWith(['cms.view']))->putJson('/api/v1/admin/cms/pages/about/draft', ['title_en' => 'x', 'body_en' => 'y'])
            ->assertForbidden();
        $this->asAdmin($editor)->putJson('/api/v1/admin/cms/pages/about/draft', ['title_en' => '', 'body_en' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['title_en', 'body_en']);
        $this->asAdmin($editor)->getJson('/api/v1/admin/cms/pages/community_guidelines')->assertNotFound();
        $this->as($this->advocate())->getJson('/api/v1/admin/cms/pages')->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }
}

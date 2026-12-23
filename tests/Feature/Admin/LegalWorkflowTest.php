<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminImportPreview;
use App\Models\LegalSource;
use App\Models\User;
use App\Services\Ai\Legal\Import\LegalImports;
use App\Services\Ai\Legal\LegalLibraryImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\LegalAiTestHelpers;
use Tests\Support\LegalImportTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 16 legal library workflow (D8): drafts, approval, archive; only published entries verify citations, ground answers
 * or satisfy the provision guard; Hindi title and category; bulk import preview and commit.
 */
class LegalWorkflowTest extends TestCase
{
    use AdminTestHelpers, AiTestHelpers, AuthTestHelpers, LegalAiTestHelpers, LegalImportTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
        $this->owner = $this->ownerAdmin();
    }

    private function admin(User $user, bool $reauth = true): static
    {
        $this->bearer($user);

        return $this->asAdmin($user, reauth: $reauth);
    }

    private function editor(): User
    {
        return $this->adminWith(['legal.view', 'legal.create', 'legal.edit']);
    }

    private function ask(User $advocate, string $question)
    {
        return $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => $question])->assertCreated();
    }

    public function test_a_draft_or_archived_entry_never_verifies_a_citation_or_answers_a_provision(): void
    {
        config(['legalworkspace.ai.library.strict_references' => 'off']);
        // A provision is answered from the library only with the strict rule on (off by default).
        config(['legalworkspace.ai.library.strict_statutes' => true]);
        $editor = $this->editor();
        $advocate = $this->practiceOwner();

        // An admin without legal.approve creates a draft; asking to publish is refused.
        $this->admin($editor)->postJson('/api/v1/admin/ai/library', [...$this->bnsAct(), 'publish' => true])
            ->assertForbidden()->assertJsonPath('meta.permission', 'legal.approve');
        $uuid = $this->admin($editor)->postJson('/api/v1/admin/ai/library', $this->bnsAct())->assertCreated()
            ->assertJsonPath('data.imported.0.publication_status', 'draft')->json('data.imported.0.uuid');
        $this->assertContains('legal_library.drafts_waiting', $this->owner->notifications()->get()->pluck('data.kind')->all());

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/library')->assertOk()->assertJsonPath('data.items', []);
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/library/{$uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertJsonPath('data.library', ['acts' => 0, 'judgments' => 0]);

        $ai = $this->recordingAi('Section 103 of the BNS punishes murder.');
        $this->ask($advocate, 'Murder under BNS?')->assertJsonPath('data.messages.1.citations.0.status', 'not_verified');
        $this->assertStringNotContainsString('shall be punished with death', $ai->lastPrompt());
        // The provision guard answers by itself: for the assistant the draft is not in the library.
        $this->ask($advocate, 'What does Section 103 of the Bharatiya Nyaya Sanhita say?')->assertJsonPath('data.messages.1.provider', 'library');

        // An approver publishes it: now it verifies, and the editor who made it is told.
        $this->admin($editor)->postJson("/api/v1/admin/ai/library/{$uuid}/publish")->assertForbidden()->assertJsonPath('meta.permission', 'legal.approve');
        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/{$uuid}/publish")->assertOk()->assertJsonPath('data.publication_status', 'published');
        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/{$uuid}/publish")->assertStatus(409);
        $this->assertContains('legal_library.published', $editor->notifications()->get()->pluck('data.kind')->all());
        $verified = $this->ask($advocate, 'Murder under BNS?')->assertJsonPath('data.messages.1.citations.0.status', 'verified');
        $conversation = $verified->json('data.conversation.uuid');

        // Archived: hidden and unused again, never deleted; a stored answer no longer shows it as verified.
        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/{$uuid}/archive", [])->assertUnprocessable();
        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/{$uuid}/archive", ['reason' => 'Superseded by a newer import'])
            ->assertOk()->assertJsonPath('data.publication_status', 'archived');
        $this->assertSame(1, LegalSource::query()->count());
        $this->ask($advocate, 'Murder under BNS?')->assertJsonPath('data.messages.1.citations.0.status', 'not_verified');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/conversations/{$conversation}")->assertOk()
            ->assertJsonPath('data.messages.1.citations.0.status', 'not_verified');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/library/{$uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/search?q=Nyaya')->assertOk()->assertJsonMissing(['uuid' => $uuid]);

        // The admin list sees every status and filters by it.
        $this->admin($editor)->getJson('/api/v1/admin/ai/library?publication=archived')->assertOk()->assertJsonCount(1, 'data.items');
        $this->admin($editor)->getJson('/api/v1/admin/ai/library?publication=published')->assertOk()->assertJsonCount(0, 'data.items');
        $this->admin($editor)->getJson('/api/v1/admin/ai/library/overview')->assertOk()
            ->assertJsonPath('data.publication', ['draft' => 0, 'published' => 0, 'archived' => 1]);
        $this->assertSame(['legal.entry.published', 'legal.entry.archived'],
            AdminAuditLog::query()->where('module', 'legal')->where('action', 'like', 'legal.entry.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_only_published_judgments_ground_an_answer(): void
    {
        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'http://localhost:11434', 'enabled' => true]);
        $this->fakeEmbeddings(['acquittal', 'cheque', 'tenant']);
        $ai = $this->recordingAi('An acquittal is reversed only when the view is perverse.');
        app(LegalImports::class)->importPayload(['sources' => [[
            'kind' => 'judgment', 'title' => 'Asha Devi v. State of Bihar', 'citations' => ['2024 INSC 735'], 'court' => 'Supreme Court of India',
            'source_url' => 'https://example.gov.in/asha.pdf', 'body' => 'The appellate court may reverse an acquittal only when the view of the trial court is perverse.',
        ]]], $this->editor(), publication: LegalSource::PUBLICATION_DRAFT);
        $entry = LegalSource::query()->sole();
        $this->assertNotNull($entry->indexed_at, 'drafts are indexed, ready for publication');
        $advocate = $this->practiceOwner();

        $this->ask($advocate, 'When can an acquittal be reversed on appeal?')->assertJsonPath('data.messages.1.sources', []);
        $this->assertStringNotContainsString('perverse', $ai->lastPrompt());

        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/{$entry->uuid}/publish")->assertOk();
        $this->ask($advocate, 'When can an acquittal be reversed on appeal?')->assertJsonPath('data.messages.1.sources.0.label', '2024 INSC 735');
        $this->assertStringContainsString('perverse', $ai->lastPrompt());
    }

    public function test_hindi_title_and_category_are_kept_with_the_entry(): void
    {
        $this->importLibrary($this->bnsAct());
        $uuid = LegalSource::query()->value('uuid');
        $editor = $this->editor();

        $this->admin($editor)->patchJson("/api/v1/admin/ai/library/{$uuid}/details", ['category' => 'taxes'])->assertUnprocessable();
        $this->admin($editor)->patchJson("/api/v1/admin/ai/library/{$uuid}/details", ['title_hi' => 'भारतीय न्याय संहिता, 2023', 'category' => 'criminal'])
            ->assertOk()->assertJsonPath('data.title_hi', 'भारतीय न्याय संहिता, 2023')->assertJsonPath('data.category', 'criminal');
        $this->admin($editor)->getJson('/api/v1/admin/ai/library?category=criminal')->assertOk()->assertJsonCount(1, 'data.items');
        $this->admin($editor)->getJson('/api/v1/admin/ai/library?category=none')->assertOk()->assertJsonCount(0, 'data.items');
        $this->admin($editor)->getJson('/api/v1/admin/ai/library/categories')->assertOk()
            ->assertJsonFragment(['key' => 'criminal', 'label' => 'Criminal law', 'entries' => 1])->assertJsonPath('data.uncategorised', 0);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'legal.entry.updated')->count());

        // Re-importing the same text keeps the admin's details (and the uuid).
        $this->assertSame(1, app(LegalLibraryImporter::class)->import($this->bnsAct())['unchanged']);
        $this->assertSame('criminal', LegalSource::query()->value('category'));

        $viewer = $this->adminWith(['legal.view']);
        $this->admin($viewer)->patchJson("/api/v1/admin/ai/library/{$uuid}/details", ['category' => 'civil'])
            ->assertForbidden()->assertJsonPath('meta.permission', 'legal.edit');
    }

    public function test_a_bulk_import_is_previewed_and_written_only_on_commit(): void
    {
        $this->importLibrary(['kind' => 'judgment', 'title' => 'Arnesh Kumar v. State of Bihar', 'citations' => ['(2014) 8 SCC 273'],
            'source_url' => 'https://main.sci.gov.in/judgments']);
        $this->importLibrary(['kind' => 'judgment', 'title' => 'Lalita Kumari v. Government of Uttar Pradesh', 'citations' => ['(2014) 2 SCC 1'], 'source_url' => 'https://main.sci.gov.in/judgments']);
        $editor = $this->editor();
        $before = LegalSource::query()->count();
        $judgment = ['kind' => 'judgment', 'title' => 'Asha Devi v. State of Bihar', 'citations' => ['2024 INSC 735'], 'source_url' => 'https://example.gov.in/asha.pdf', 'body' => 'Text.'];
        $file = UploadedFile::fake()->createWithContent('library.json', json_encode(['sources' => [
            $judgment,
            $judgment,
            ['kind' => 'judgment', 'title' => 'Lalita Kumari v. Government of Uttar Pradesh', 'citations' => ['(2014) 2 SCC 1'], 'source_url' => 'https://main.sci.gov.in/judgments'],
            ['kind' => 'judgment', 'title' => 'Arnesh Kumar v. State of Bihar', 'citations' => ['(2014) 8 SCC 273', '2014 INSC 463'], 'source_url' => 'https://main.sci.gov.in/judgments'],
            ['kind' => 'judgment', 'title' => 'No source'],
            $this->bnsAct(), // act text from India Code: refused until the owner has permission
        ]]));

        $preview = $this->admin($editor)->post('/api/v1/admin/ai/library/import-previews', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('data.counts', ['total' => 6, 'new' => 1, 'update' => 1, 'duplicate' => 2, 'invalid' => 2])
            ->assertJsonPath('data.rows.0.outcome', 'new')
            ->assertJsonPath('data.rows.1.reason_codes', ['repeated_in_file'])
            ->assertJsonPath('data.rows.2.reason_codes', ['same_as_existing'])
            ->assertJsonPath('data.rows.3.outcome', 'update')->assertJsonPath('data.rows.3.entry.publication_status', 'published')
            ->assertJsonPath('data.rows.4.outcome', 'invalid')
            ->assertJsonPath('data.rows.5.reason_codes', ['india_code_text_not_permitted'])
            ->json('data.uuid');
        $this->assertSame($before, LegalSource::query()->count(), 'a preview writes nothing');

        // Only its maker can see or commit it; committing needs re-authentication; updating a published entry needs legal.approve.
        $other = $this->editor();
        $this->admin($other)->getJson("/api/v1/admin/ai/library/import-previews/{$preview}")->assertNotFound();
        $this->admin($editor, reauth: false)->postJson("/api/v1/admin/ai/library/import-previews/{$preview}/commit")
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->admin($editor)->postJson("/api/v1/admin/ai/library/import-previews/{$preview}/commit")
            ->assertForbidden()->assertJsonPath('meta.permission', 'legal.approve');
        $this->assertSame($before, LegalSource::query()->count());

        // The owner previews the same file and commits: one new entry (published, an approver), one update in place.
        $mine = $this->admin($this->owner)->post('/api/v1/admin/ai/library/import-previews', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->json('data.uuid');
        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/import-previews/{$mine}/commit", ['publish' => false])->assertCreated()
            ->assertJsonPath('data.created', 1)->assertJsonPath('data.updated', 1)->assertJsonPath('data.publication', 'draft');
        $this->assertSame('draft', LegalSource::query()->where('title', 'Asha Devi v. State of Bihar')->value('publication_status'));
        $arnesh = LegalSource::query()->where('title', 'Arnesh Kumar v. State of Bihar')->sole();
        $this->assertSame(['published', 2], [$arnesh->publication_status, $arnesh->version]);
        $this->admin($this->owner)->postJson("/api/v1/admin/ai/library/import-previews/{$mine}/commit")->assertStatus(409)->assertJsonPath('code', 'preview_committed');
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'legal.import.committed')->count());

        // An expired preview cannot be committed.
        AdminImportPreview::query()->where('uuid', $preview)->update(['expires_at' => now()->subMinute()]);
        $this->admin($editor)->postJson("/api/v1/admin/ai/library/import-previews/{$preview}/commit")->assertStatus(410)->assertJsonPath('code', 'preview_expired');

        // Bad files and permissions.
        $this->admin($editor)->post('/api/v1/admin/ai/library/import-previews', ['file' => UploadedFile::fake()->createWithContent('x.json', 'not json')], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->admin($editor)->postJson('/api/v1/admin/ai/library/import-previews', ['sources' => []])->assertUnprocessable();
        $this->admin($this->adminWith(['legal.view']))->postJson('/api/v1/admin/ai/library/import-previews', ['sources' => [$judgment]])
            ->assertForbidden()->assertJsonPath('meta.permission', 'legal.create');
        $advocate = $this->practiceOwner();
        $this->adminWith(['legal.view', 'legal.create'], $advocate);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/admin/ai/library/import-previews', ['sources' => [$judgment]])
            ->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }
}

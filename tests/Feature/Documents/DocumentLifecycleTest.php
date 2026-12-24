<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentActivity;
use App\Models\DocumentVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 06: editing, search and filters, archive, versions, preview and
 * download, folders, text extraction retries and the activity log.
 */
class DocumentLifecycleTest extends TestCase
{
    use AuthTestHelpers, DocumentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
    }

    public function test_rename_move_retag_and_recategorize_are_logged(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $uuid = $this->uploadOne($headers, $case, ['title' => 'Draft', 'tags' => ['bail']]);
        $folder = $this->as($headers)->postJson("/api/v1/cases/{$case->uuid}/document-folders", ['name' => 'Orders'])->json('data.uuid');

        $this->as($headers)->patchJson("/api/v1/documents/{$uuid}", [
            'title' => 'Final bail order',
            'folder' => $folder,
            'category' => 'order',
            'tags' => ['Bail', 'High Court'],
            'description' => 'Certified copy',
        ])->assertOk()
            ->assertJsonPath('data.document.title', 'Final bail order')
            ->assertJsonPath('data.document.folder.name', 'Orders')
            ->assertJsonPath('data.document.category', 'order')
            ->assertJsonPath('data.document.tags', ['High Court', 'bail']);

        $activity = $this->as($headers)->getJson("/api/v1/documents/{$uuid}/activity")->assertOk()->json('data.items');
        $types = array_column($activity, 'type');
        $this->assertSame(['updated', 'moved', 'renamed', 'uploaded'], $types);
        $this->assertSame(['from' => 'Draft', 'to' => 'Final bail order'], $activity[2]['properties']);
        $this->assertSame(['from' => null, 'to' => 'Orders'], $activity[1]['properties']);
        $this->assertEqualsCanonicalizing(['description', 'category', 'tags'], $activity[0]['properties']['fields']);
        $this->assertSame($owner->name, $activity[0]['actor']['name']);
        $this->assertArrayNotHasKey('ip_address', $activity[0]);

        // Tags are reused case-insensitively across the practice and offered for autocomplete.
        $this->assertSame(['High Court', 'bail'], $this->as($headers)->getJson('/api/v1/document-tags')->assertOk()->json('data'));

        $this->as($headers)->patchJson("/api/v1/documents/{$uuid}", ['tags' => array_fill(0, 11, 'x')])->assertUnprocessable();
        $this->as($headers)->patchJson("/api/v1/documents/{$uuid}", ['category' => 'spaceship'])->assertUnprocessable();
    }

    public function test_search_covers_title_tags_file_names_and_extracted_text_with_filters(): void
    {
        $owner = $this->practiceOwner();
        $first = $this->caseOf($owner);
        $second = $this->caseOf($owner);
        $headers = $this->bearer($owner);

        $petition = $this->uploadOne($headers, $first, ['title' => 'Petition', 'category' => 'petition'], $this->pdfFile('w.pdf', 'Prayer for interim relief under Section 438'));
        $photo = $this->uploadOne($headers, $second, ['title' => 'Site photo', 'category' => 'evidence', 'tags' => ['Inspection']], $this->pngFile('site.png'));
        $notes = $this->uploadOne($headers, $second, ['title' => 'Notes', 'category' => 'other'], $this->textFile('hearing-notes.txt', 'सुनवाई अगले सप्ताह'));

        $search = fn (string $query) => array_column($this->as($headers)->getJson('/api/v1/documents?'.$query)->assertOk()->json('data.items'), 'uuid');

        $this->assertSame([$petition], $search('q=section+438'));
        $this->assertSame([$photo], $search('q=inspect'));
        $this->assertSame([$notes], $search('q=hearing-notes'));
        $this->assertSame([$notes], $search('q='.urlencode('सुनवाई')));
        $this->assertSame([$photo], $search('q='.urlencode('वकालतनामा')), 'image OCR text is searchable');
        $this->assertSame([], $search('q=100%25'));

        $match = $this->as($headers)->getJson('/api/v1/documents?q=interim')->json('data.items.0.match');
        $this->assertStringContainsString('interim relief', (string) $match);

        $this->assertEqualsCanonicalizing([$photo, $notes], $search("case={$second->uuid}"));
        $this->assertSame([$petition], $search('category=petition'));
        $this->assertSame([$photo], $search('type=image'));
        $this->assertSame([$petition], $search('type=pdf'));
        $this->assertSame([$notes], $search('type=text'));
        $this->assertSame([$photo], $search('tag=inspection'));
        $this->assertSame(['Notes', 'Petition', 'Site photo'], array_column($this->as($headers)->getJson('/api/v1/documents?sort=title')->json('data.items'), 'title'));
        $this->assertSame(3, $this->as($headers)->getJson('/api/v1/documents?per_page=2')->json('data.pagination.total'));
        $this->assertCount(2, $search('per_page=2'));
        $this->assertSame([], $search('shared=yes'));
        $this->assertCount(3, $search('text=completed'));
    }

    public function test_archive_hides_and_freezes_a_document_until_restored(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $uuid = $this->uploadOne($headers, $case);

        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/archive")->assertOk()->assertJsonPath('data.document.archived_at', fn ($v) => $v !== null);
        $this->assertSame([], $this->as($headers)->getJson('/api/v1/documents')->json('data.items'));
        $this->assertSame([$uuid], array_column($this->as($headers)->getJson('/api/v1/documents?state=archived')->json('data.items'), 'uuid'));
        $this->assertCount(1, $this->as($headers)->getJson('/api/v1/documents?state=all')->json('data.items'));

        // Archived: still readable and downloadable, but not editable.
        $this->as($headers)->get("/api/v1/documents/{$uuid}/download")->assertOk();
        $this->as($headers)->patchJson("/api/v1/documents/{$uuid}", ['title' => 'x'])->assertStatus(409)->assertJsonPath('code', 'document_archived');
        $this->as($headers)->post("/api/v1/documents/{$uuid}/versions", ['file' => $this->pdfFile()], ['Accept' => 'application/json'])->assertStatus(409);

        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/restore")->assertOk()->assertJsonPath('data.document.archived_at', null);
        $this->as($headers)->patchJson("/api/v1/documents/{$uuid}", ['title' => 'Back'])->assertOk();

        // Files are never deleted by archiving.
        $this->assertCount(1, Storage::disk('documents')->allFiles());
        $types = DocumentActivity::query()->orderBy('id')->pluck('type')->map->value->all();
        $this->assertSame(['uploaded', 'archived', 'downloaded', 'restored', 'renamed'], $types);
    }

    public function test_versions_are_added_and_restored_without_rewriting_history(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $uuid = $this->uploadOne($headers, $case, ['title' => 'Agreement'], $this->pdfFile('v1.pdf', 'First draft of the sale agreement'));

        $this->as($headers)->post("/api/v1/documents/{$uuid}/versions", ['file' => $this->docxFile('v2.docx', 'Second draft with revised payment terms')], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.version_number', 2)->assertJsonPath('data.extension', 'docx');
        $this->as($headers)->post("/api/v1/documents/{$uuid}/versions", ['file' => $this->rawFile('v3.pdf', 'nope')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['file']);

        $detail = $this->as($headers)->getJson("/api/v1/documents/{$uuid}")->assertOk()->json('data');
        $this->assertSame(2, $detail['document']['versions_count']);
        $this->assertSame('docx', $detail['document']['file']['extension']);
        $this->assertFalse($detail['document']['file']['previewable']);
        $this->assertSame([2, 1], array_column($detail['versions'], 'version_number'));

        // Search follows the current version's text.
        $this->assertCount(1, $this->as($headers)->getJson('/api/v1/documents?q=payment+terms')->json('data.items'));
        $this->assertSame([], $this->as($headers)->getJson('/api/v1/documents?q=first+draft')->json('data.items'));

        // Restoring version 1 makes a new version 3 (a copy) and reuses its text without OCR.
        $first = $detail['versions'][1]['uuid'];
        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/versions/{$first}/restore")->assertCreated()
            ->assertJsonPath('data.version_number', 3)
            ->assertJsonPath('data.source', 'restore')
            ->assertJsonPath('data.extension', 'pdf');
        $current = DocumentVersion::query()->where('version_number', 3)->sole();
        $this->assertSame('pdf-text', $current->ocr_engine);
        $this->assertStringContainsString('sale agreement', $current->ocr_text);
        $this->assertSame(DocumentVersion::query()->where('version_number', 1)->value('checksum_sha256'), $current->checksum_sha256);
        $this->assertCount(3, Storage::disk('documents')->allFiles());

        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/versions/{$current->uuid}/restore")->assertStatus(409);

        // An earlier version can still be downloaded on its own.
        $this->as($headers)->get("/api/v1/documents/{$uuid}/download?version={$detail['versions'][0]['uuid']}")
            ->assertOk()->assertDownload('Agreement.docx');
        $this->as($headers)->get("/api/v1/documents/{$uuid}/download?version=".fake()->uuid())->assertNotFound();

        $types = array_column($this->as($headers)->getJson("/api/v1/documents/{$uuid}/activity")->json('data.items'), 'type');
        $this->assertSame(['downloaded', 'version_restored', 'version_added', 'uploaded'], $types);
    }

    public function test_a_file_missing_from_the_disk_is_a_404_not_a_server_error(): void
    {
        $owner = $this->practiceOwner();
        $headers = $this->bearer($owner);
        $pdf = $this->uploadOne($headers, $this->caseOf($owner));
        // A copy of the database without its files, as on a developer's machine.
        Storage::disk('documents')->delete(DocumentVersion::query()->sole()->path);

        $this->as($headers)->getJson("/api/v1/documents/{$pdf}/preview")->assertNotFound()->assertJsonPath('code', 'file_missing');
        $this->as($headers)->getJson("/api/v1/documents/{$pdf}/download")->assertNotFound()->assertJsonPath('code', 'file_missing');
    }

    public function test_preview_and_download_are_private_and_typed(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $pdf = $this->uploadOne($headers, $case, ['title' => 'Order / copy'], $this->pdfFile());
        $image = $this->uploadOne($headers, $case, [], $this->pngFile('photo.png'));
        $docx = $this->uploadOne($headers, $case, [], $this->docxFile());

        $preview = $this->as($headers)->get("/api/v1/documents/{$pdf}/preview")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $preview->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', (string) $preview->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $preview->streamedContent());

        $this->as($headers)->get("/api/v1/documents/{$image}/preview")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as($headers)->getJson("/api/v1/documents/{$docx}/preview")->assertStatus(415)->assertJsonPath('code', 'not_previewable');
        $this->as($headers)->get("/api/v1/documents/{$docx}/download")->assertOk()->assertDownload('notes.docx');

        // The title's slash is dropped from the file name.
        $download = $this->as($headers)->get("/api/v1/documents/{$pdf}/download")->assertOk()->assertDownload('Order  copy.pdf');
        $this->assertStringStartsWith('attachment', (string) $download->headers->get('Content-Disposition'));

        // Repeated previews within a few minutes are logged once per document (PDF + image here).
        $this->as($headers)->get("/api/v1/documents/{$pdf}/preview")->assertOk();
        $this->assertSame(2, DocumentActivity::query()->where('type', 'viewed')->count());

        // The extracted text is available to the case team.
        $this->as($headers)->getJson("/api/v1/documents/{$pdf}/text")->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.engine', 'pdf-text');
    }

    public function test_folders_are_per_case_with_unique_names_and_kept_when_not_empty(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $other = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $base = "/api/v1/cases/{$case->uuid}/document-folders";

        $pleadings = $this->as($headers)->postJson($base, ['name' => 'Pleadings'])->assertCreated()->json('data.uuid');
        $this->as($headers)->postJson($base, ['name' => 'pleadings'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->as($headers)->postJson($base, ['name' => ''])->assertUnprocessable();
        $this->as($headers)->postJson("/api/v1/cases/{$other->uuid}/document-folders", ['name' => 'Pleadings'])->assertCreated();
        $evidence = $this->as($headers)->postJson($base, ['name' => 'Evidence'])->assertCreated()->json('data.uuid');

        $this->uploadOne($headers, $case, ['folder' => $pleadings]);
        $this->uploadOne($headers, $case);

        $folders = $this->as($headers)->getJson($base)->assertOk()->json('data');
        $this->assertSame(['Evidence', 'Pleadings'], array_column($folders, 'name'));
        $this->assertSame([0, 1], array_column($folders, 'documents_count'));

        $this->assertCount(1, $this->as($headers)->getJson("/api/v1/documents?case={$case->uuid}&folder=none")->json('data.items'));
        $this->assertCount(1, $this->as($headers)->getJson("/api/v1/documents?folder={$pleadings}")->json('data.items'));

        $this->as($headers)->patchJson("{$base}/{$evidence}", ['name' => 'Exhibits'])->assertOk()->assertJsonPath('data.name', 'Exhibits');
        $this->as($headers)->deleteJson("{$base}/{$pleadings}")->assertStatus(409)->assertJsonPath('code', 'folder_not_empty');
        $this->as($headers)->deleteJson("{$base}/{$evidence}")->assertOk();
        $this->as($headers)->deleteJson("/api/v1/cases/{$other->uuid}/document-folders/{$pleadings}")->assertNotFound();

        // Another practice cannot see or change them.
        $this->as($this->bearer($this->practiceOwner()))->getJson($base)->assertNotFound();
    }

    public function test_text_extraction_failures_are_recorded_and_can_be_retried(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);

        $this->ocr->fail = 'unavailable';
        $uuid = $this->uploadOne($headers, $case, [], $this->pngFile());
        $this->as($headers)->getJson("/api/v1/documents/{$uuid}")->assertJsonPath('data.document.text.status', 'unavailable');

        $this->ocr->fail = 'error';
        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/text/retry")->assertOk();
        $version = DocumentVersion::query()->sole();
        $this->assertSame('failed', $version->ocr_status->value);
        $this->assertStringContainsString('engine crashed', (string) $version->ocr_error);

        $this->ocr->fail = null;
        $this->ocr->text = '   ';
        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/text/retry")->assertOk();
        $this->assertSame('no_text', $version->fresh()->ocr_status->value);

        $this->ocr->text = 'Rent agreement';
        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/text/retry")->assertOk()
            ->assertJsonPath('data.document.text.status', 'completed')
            ->assertJsonPath('data.document.text.excerpt', 'Rent agreement');

        // Nothing to retry once the text has been read.
        $this->as($headers)->postJson("/api/v1/documents/{$uuid}/text/retry")->assertStatus(409);
        $this->assertSame(3, DocumentActivity::query()->where('type', 'ocr_requested')->count());
    }

    public function test_writes_to_documents_of_an_archived_case_are_refused(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $uuid = $this->uploadOne($headers, $case);
        $case->forceFill(['archived_at' => now()])->save();

        $this->as($headers)->patchJson("/api/v1/documents/{$uuid}", ['title' => 'x'])->assertStatus(409)->assertJsonPath('code', 'case_archived');
        $this->as($headers)->putJson("/api/v1/documents/{$uuid}/shares", ['clients' => []])->assertStatus(409);
        $this->as($headers)->postJson("/api/v1/cases/{$case->uuid}/document-folders", ['name' => 'x'])->assertStatus(409);
        $this->as($headers)->getJson("/api/v1/documents/{$uuid}")->assertOk()->assertJsonPath('data.document.case.archived', true);
    }
}

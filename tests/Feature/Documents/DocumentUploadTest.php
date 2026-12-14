<?php

namespace Tests\Feature\Documents;

use App\Enums\CaseActivityType;
use App\Enums\MembershipRole;
use App\Enums\PlatformRole;
use App\Models\Document;
use App\Models\DocumentVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 06: uploading documents to a case (several at once), file checks,
 * private storage and text extraction on upload.
 */
class DocumentUploadTest extends TestCase
{
    use AuthTestHelpers, DocumentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
    }

    public function test_several_files_become_separate_documents_on_the_private_disk(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner, [], ['title' => 'Sharma v. State']);

        $response = $this->uploadTo($this->bearer($owner), $case, [
            $this->pdfFile('Writ_petition.pdf'),
            $this->pngFile('evidence photo.png'),
        ], ['category' => 'evidence', 'tags' => ['Bail', ' urgent ']])->assertCreated();

        $items = $response->json('data.items');
        $this->assertCount(2, $items);
        $this->assertSame(['Writ petition', 'evidence photo'], array_column($items, 'title'));
        $this->assertSame('evidence', $items[0]['category']);
        $this->assertSame(['Bail', 'urgent'], $items[0]['tags']);
        $this->assertSame('Sharma v. State', $items[0]['case']['title']);
        $this->assertSame(1, $items[0]['file']['version_number']);
        $this->assertSame('pdf', $items[0]['file']['extension']);
        $this->assertTrue($items[0]['file']['previewable']);
        $this->assertSame([400, 300], [$items[1]['file']['width'], $items[1]['file']['height']]);

        // Stored under generated names on the private disk; no internal ids or paths in the API.
        $version = DocumentVersion::query()->where('original_name', 'Writ_petition.pdf')->firstOrFail();
        Storage::disk('documents')->assertExists($version->path);
        $this->assertStringNotContainsString('Writ_petition', $version->path);
        $this->assertStringEndsWith('.pdf', $version->path);
        $this->assertSame(64, strlen($version->checksum_sha256));
        $json = (string) $response->getContent();
        $this->assertStringNotContainsString($version->path, $json);
        $this->assertArrayNotHasKey('id', $items[0]);
        $this->assertArrayNotHasKey('path', $items[0]['file']);

        // The case timeline records one entry for the batch.
        $entry = $case->activities()->where('type', CaseActivityType::DocumentAdded->value)->sole();
        $this->assertSame(2, $entry->properties['count']);
    }

    public function test_text_is_read_on_upload_from_pdf_text_layers_images_docx_and_txt(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);

        $items = $this->uploadTo($this->bearer($owner), $case, [
            $this->pdfFile('petition.pdf', 'Writ petition under Article 226'),
            $this->pngFile('page.png'),
            $this->docxFile('draft.docx', 'Draft affidavit for the bail hearing'),
            $this->textFile('note.txt', "Hearing notes\nसुनवाई के नोट्स"),
        ])->assertCreated()->json('data.items');

        $versions = DocumentVersion::query()->orderBy('id')->get();
        $this->assertSame(['completed', 'completed', 'completed', 'completed'], $versions->pluck('ocr_status')->map->value->all());
        $this->assertSame(['pdf-text', 'fake-ocr', 'docx-text', 'plain-text'], $versions->pluck('ocr_engine')->all());
        $this->assertStringContainsString('Article 226', $versions[0]->ocr_text);
        $this->assertSame(1, $versions[0]->page_count);
        $this->assertStringContainsString('वकालतनामा', $versions[1]->ocr_text);
        $this->assertSame('eng+hin', $versions[1]->ocr_languages);
        $this->assertSame(91.5, (float) $versions[1]->ocr_confidence);
        $this->assertStringContainsString('bail hearing', $versions[2]->ocr_text);
        $this->assertStringContainsString('सुनवाई', $versions[3]->ocr_text);

        // Only the image went through OCR, with both languages.
        $this->assertSame([['images' => 1, 'languages' => 'eng+hin', 'sizes' => [[400, 300]]]], $this->ocr->calls);
        $this->assertNotEmpty($items[0]['uuid']);
    }

    public function test_a_scanned_pdf_without_a_text_layer_is_marked_not_supported_and_xlsx_is_skipped(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);

        $this->uploadTo($this->bearer($owner), $case, [$this->imageOnlyPdf()])->assertCreated()
            ->assertJsonPath('data.items.0.text.status', 'not_supported');

        $version = DocumentVersion::query()->sole();
        $this->assertSame('scanned_pdf_without_text', $version->ocr_error);
        $this->assertSame([], $this->ocr->calls);
    }

    public function test_file_type_size_and_content_are_checked(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);

        $cases = [
            'script.html' => $this->rawFile('script.html', '<script>alert(1)</script>'),
            'drawing.svg' => $this->rawFile('drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            'tool.exe' => $this->rawFile('tool.exe', "MZ\x90\x00"),
            'text renamed to pdf' => $this->rawFile('fake.pdf', 'not really a pdf at all'),
            'pdf renamed to png' => $this->rawFile('fake.png', (string) file_get_contents($this->pdfFile()->getRealPath())),
            'empty' => $this->rawFile('empty.txt', ''),
        ];
        foreach ($cases as $label => $file) {
            $this->uploadTo($headers, $case, [$file])->assertUnprocessable()->assertJsonValidationErrors(['files.0'], 'errors', $label);
        }

        config(['legalworkspace.documents.max_upload_mb' => 1]);
        $big = $this->rawFile('big.txt', str_repeat('a', 1024 * 1024 + 10));
        $this->uploadTo($headers, $case, [$big])->assertUnprocessable()->assertJsonValidationErrors(['files.0']);

        config(['legalworkspace.documents.max_files_per_upload' => 2]);
        $this->uploadTo($headers, $case, [$this->textFile('a.txt'), $this->textFile('b.txt'), $this->textFile('c.txt')])
            ->assertUnprocessable()->assertJsonValidationErrors(['files']);

        $this->withHeaders($headers)->post("/api/v1/cases/{$case->uuid}/documents", ['files' => [$this->pdfFile()]], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['category']);

        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_hindi_validation_messages(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);

        $message = $this->withHeaders($this->bearer($owner) + ['Accept-Language' => 'hi'])
            ->post("/api/v1/cases/{$case->uuid}/documents", ['files' => [$this->rawFile('x.exe', 'MZ')], 'category' => 'other'], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->json('errors')['files.0'][0];

        $this->assertSame(__('documents.validation.type', ['types' => implode(', ', array_keys(config('legalworkspace.documents.types')))], 'hi'), $message);
    }

    public function test_uploads_need_an_open_case_in_scope(): void
    {
        $owner = $this->practiceOwner();
        $member = $this->practiceMember($owner);
        $ownersCase = $this->caseOf($owner);
        $otherPractice = $this->practiceOwner();

        // A member who is not owner/admin cannot reach the owner's case; another practice neither.
        $this->uploadTo($this->bearer($member), $ownersCase, [$this->pdfFile()])->assertNotFound();
        $this->uploadTo($this->bearer($otherPractice), $ownersCase, [$this->pdfFile()])->assertNotFound();

        $ownersCase->forceFill(['archived_at' => now()])->save();
        $this->uploadTo($this->bearer($owner), $ownersCase, [$this->pdfFile()])->assertStatus(409)->assertJsonPath('code', 'case_archived');

        // Clients never reach advocate endpoints.
        $client = $this->makeUser(PlatformRole::Client);
        $this->uploadTo($this->bearer($client), $this->caseOf($owner), [$this->pdfFile()])->assertForbidden();
        $this->assertSame(0, Document::query()->count());
    }

    public function test_an_admin_member_can_upload_to_any_case_of_the_practice(): void
    {
        $owner = $this->practiceOwner();
        $admin = $this->practiceMember($owner, MembershipRole::Admin);
        $case = $this->caseOf($owner);

        $this->uploadTo($this->bearer($admin), $case, [$this->pdfFile()])->assertCreated()
            ->assertJsonPath('data.items.0.uploaded_by.name', $admin->name);
    }

    public function test_uploading_into_a_folder_of_another_case_is_refused(): void
    {
        $owner = $this->practiceOwner();
        $headers = $this->bearer($owner);
        $first = $this->caseOf($owner);
        $second = $this->caseOf($owner);
        $folder = $this->withHeaders($headers)->postJson("/api/v1/cases/{$first->uuid}/document-folders", ['name' => 'Pleadings'])
            ->assertCreated()->json('data.uuid');

        $this->uploadTo($headers, $second, [$this->pdfFile()], ['folder' => $folder])->assertUnprocessable();
        $this->uploadTo($headers, $first, [$this->pdfFile()], ['folder' => $folder])->assertCreated()
            ->assertJsonPath('data.items.0.folder.name', 'Pleadings');
    }
}

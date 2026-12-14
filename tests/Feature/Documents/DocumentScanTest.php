<?php

namespace Tests\Feature\Documents;

use App\Models\DocumentVersion;
use App\Services\Documents\Ocr\OcrEngineFactory;
use App\Services\Documents\Ocr\OcrUnavailableException;
use App\Services\Documents\Ocr\TesseractJsEngine;
use App\Support\PlatformConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use Tests\Support\AuthTestHelpers;
use Tests\Support\DocumentTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Phase 06: camera / image scanning (rotate, crop, combine into a PDF or keep
 * one image), OCR of scanned pages, the OCR engines and the public config.
 */
class DocumentScanTest extends TestCase
{
    use AuthTestHelpers, DocumentTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->setUpDocuments();
    }

    public function test_pages_are_rotated_cropped_and_combined_into_one_pdf_that_is_ocr_read(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);

        $detail = $this->as($this->bearer($owner))->post("/api/v1/cases/{$case->uuid}/documents/scan", [
            'pages' => [$this->jpegFile('p1.jpg', 400, 300), $this->pngFile('p2.png', 300, 500)],
            // Page 1: turned 90° clockwise (300×400), then the top half kept (300×200).
            'rotations' => [90, 0],
            'crops' => [['x' => 0, 'y' => 0, 'width' => 1, 'height' => 0.5], null],
            'format' => 'pdf',
            'title' => 'Signed vakalatnama',
            'category' => 'vakalatnama',
            'tags' => ['scan'],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data');

        $this->assertSame('Signed vakalatnama', $detail['document']['title']);
        $file = $detail['document']['file'];
        $this->assertSame(['pdf', 'application/pdf', 2, 'scan'], [$file['extension'], $file['mime_type'], $file['page_count'], $file['source']]);
        $this->assertSame('Signed vakalatnama.pdf', $file['original_name']);

        $version = DocumentVersion::query()->sole();
        $pdf = (new Parser)->parseContent(Storage::disk('documents')->get($version->path));
        $this->assertCount(2, $pdf->getPages());

        // OCR read the processed page images (not the PDF), in order, with the crop and rotation applied.
        $this->assertSame([['images' => 2, 'languages' => 'eng+hin', 'sizes' => [[300, 200], [300, 500]]]], $this->ocr->calls);
        $this->assertSame('completed', $version->ocr_status->value);
        $this->assertStringContainsString('वकालतनामा', $version->ocr_text);

        // The temporary page images are gone; only the PDF is stored.
        $this->assertSame([$version->path], Storage::disk('documents')->allFiles());
        $this->assertSame(['scanned'], array_column($this->as($this->bearer($owner))->getJson("/api/v1/documents/{$detail['document']['uuid']}/activity")->json('data.items'), 'type'));
    }

    public function test_a_single_page_can_be_kept_as_a_cropped_image(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);

        $file = $this->as($this->bearer($owner))->post("/api/v1/cases/{$case->uuid}/documents/scan", [
            'pages' => [$this->pngFile('id.png', 800, 600)],
            'rotations' => [180],
            'crops' => [['x' => 0.25, 'y' => 0.25, 'width' => 0.5, 'height' => 0.5]],
            'format' => 'image',
            'title' => 'Aadhaar copy',
            'category' => 'identity',
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.document.file');

        $this->assertSame(['jpg', 'image/jpeg', 400, 300], [$file['extension'], $file['mime_type'], $file['width'], $file['height']]);
        $this->assertTrue($file['previewable']);
    }

    public function test_scan_input_is_validated(): void
    {
        $owner = $this->practiceOwner();
        $case = $this->caseOf($owner);
        $headers = $this->bearer($owner);
        $scan = fn (array $data) => $this->as($headers)->post("/api/v1/cases/{$case->uuid}/documents/scan", $data + ['title' => 'Scan', 'category' => 'other'], ['Accept' => 'application/json']);

        $scan(['pages' => [$this->pdfFile()]])->assertUnprocessable()->assertJsonValidationErrors(['pages.0']);
        $scan(['pages' => [$this->rawFile('fake.jpg', 'not an image')]])->assertUnprocessable()->assertJsonValidationErrors(['pages.0']);
        $scan(['pages' => [$this->pngFile(), $this->pngFile()], 'format' => 'image'])->assertUnprocessable()->assertJsonValidationErrors(['format']);
        $scan(['pages' => [$this->pngFile()], 'rotations' => [45]])->assertUnprocessable()->assertJsonValidationErrors(['rotations.0']);
        $scan(['pages' => [$this->pngFile()], 'crops' => [['x' => 2, 'y' => 0, 'width' => 0, 'height' => 1]]])
            ->assertUnprocessable()->assertJsonValidationErrors(['crops.0.x', 'crops.0.width']);
        $scan(['pages' => []])->assertUnprocessable()->assertJsonValidationErrors(['pages']);

        config(['legalworkspace.documents.scan_max_pages' => 2]);
        $scan(['pages' => [$this->pngFile(), $this->pngFile(), $this->pngFile()]])->assertUnprocessable()->assertJsonValidationErrors(['pages']);

        $this->as($headers)->post("/api/v1/cases/{$case->uuid}/documents/scan", ['pages' => [$this->pngFile()], 'category' => 'other'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors(['title']);
        $this->assertSame([], Storage::disk('documents')->allFiles());
    }

    public function test_ocr_engines_are_chosen_by_configuration(): void
    {
        config(['legalworkspace.documents.ocr.engine' => 'none']);
        $this->assertSame('none', OcrEngineFactory::make()->name());

        config(['legalworkspace.documents.ocr.engine' => 'tesseract-js']);
        $this->assertSame('tesseract-js', OcrEngineFactory::make()->name());

        config(['legalworkspace.documents.ocr.engine' => 'tesseract']);
        $this->assertSame('tesseract', OcrEngineFactory::make()->name());

        // A missing program means "unavailable", never a crash.
        config(['legalworkspace.documents.ocr.engine' => 'tesseract', 'legalworkspace.documents.ocr.tesseract_binary' => 'definitely-not-installed-ocr']);
        $this->expectException(OcrUnavailableException::class);
        OcrEngineFactory::make()->recognize([$this->pngFile()->getRealPath()], 'eng');
    }

    public function test_the_local_tesseract_js_helper_reads_english_text(): void
    {
        if (! is_dir(base_path('ocr/node_modules/tesseract.js'))) {
            $this->markTestSkipped('Local OCR helper not installed (npm install in backend/ocr).');
        }
        $font = 'C:/Windows/Fonts/arial.ttf';
        if (! is_file($font)) {
            $this->markTestSkipped('No TrueType font to draw the sample text.');
        }

        $image = imagecreatetruecolor(900, 160);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
        imagettftext($image, 40, 0, 30, 100, (int) imagecolorallocate($image, 0, 0, 0), $font, 'Bail application 2026');
        $path = sys_get_temp_dir().'/lw-ocr-sample-'.uniqid().'.png';
        imagepng($image, $path);

        try {
            $result = app(TesseractJsEngine::class)->recognize([$path], 'eng+hin');
        } finally {
            @unlink($path);
        }

        $this->assertStringContainsString('Bail application 2026', $result->text);
        $this->assertGreaterThan(60, $result->confidence);
    }

    public function test_public_config_exposes_document_limits_without_internals(): void
    {
        config(['legalworkspace.documents.ocr.engine' => 'tesseract-js']);
        $documents = PlatformConfig::publicPayload()['documents'];

        $this->assertSame(25, $documents['max_upload_mb']);
        $this->assertSame(10, $documents['max_files_per_upload']);
        $this->assertSame(30, $documents['scan_max_pages']);
        $this->assertContains('pdf', $documents['allowed_extensions']);
        $this->assertNotContains('svg', $documents['allowed_extensions']);
        $this->assertTrue($documents['ocr_enabled']);
        $this->assertSame(['eng', 'hin'], $documents['ocr_languages']);
        $this->assertArrayNotHasKey('disk', $documents);
        $this->assertArrayNotHasKey('node_binary', $documents);

        config(['legalworkspace.documents.ocr.engine' => 'none']);
        $this->assertFalse(PlatformConfig::publicPayload()['documents']['ocr_enabled']);
    }
}

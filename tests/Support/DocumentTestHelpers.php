<?php

namespace Tests\Support;

use App\Models\LegalCase;
use App\Services\Documents\Ocr\OcrEngine;
use FPDF;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use ZipArchive;

/**
 * Phase 06 fixtures: a fake private documents disk, a fake OCR engine and
 * real files (PDF with a text layer, PNG/JPEG via GD, DOCX, TXT) so the
 * content checks run against genuine bytes.
 */
trait DocumentTestHelpers
{
    protected FakeOcrEngine $ocr;

    protected function setUpDocuments(): void
    {
        Storage::fake('documents');
        $this->ocr = new FakeOcrEngine;
        $this->app->instance(OcrEngine::class, $this->ocr);
    }

    protected function pdfFile(string $name = 'petition.pdf', string $text = 'Writ petition under Article 226 of the Constitution of India'): UploadedFile
    {
        $pdf = new FPDF;
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->MultiCell(0, 8, $text);
        $path = $this->tempFile('pdf');
        $pdf->Output('F', $path);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    /** A PDF whose pages are only images (no text layer), like a phone scan from another app. */
    protected function imageOnlyPdf(string $name = 'scan.pdf'): UploadedFile
    {
        $png = $this->pngPath(300, 400);
        $pdf = new FPDF;
        $pdf->AddPage();
        $pdf->Image($png, 10, 10, 100, 0, 'PNG');
        $path = $this->tempFile('pdf');
        $pdf->Output('F', $path);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    protected function pngFile(string $name = 'photo.png', int $width = 400, int $height = 300): UploadedFile
    {
        return new UploadedFile($this->pngPath($width, $height), $name, 'image/png', null, true);
    }

    protected function jpegFile(string $name = 'page.jpg', int $width = 400, int $height = 300): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 250, 250, 250));
        imagefilledrectangle($image, 10, 10, (int) ($width / 2), (int) ($height / 2), (int) imagecolorallocate($image, 20, 20, 20));
        $path = $this->tempFile('jpg');
        imagejpeg($image, $path, 90);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    protected function docxFile(string $name = 'notes.docx', string $text = 'Draft affidavit for the bail hearing'): UploadedFile
    {
        $path = $this->tempFile('docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.htmlspecialchars($text).'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    protected function textFile(string $name = 'note.txt', string $text = "Hearing notes\nसुनवाई के नोट्स"): UploadedFile
    {
        $path = $this->tempFile('txt');
        file_put_contents($path, $text);

        return new UploadedFile($path, $name, 'text/plain', null, true);
    }

    /** Arbitrary bytes under any name (for content-mismatch checks). */
    protected function rawFile(string $name, string $content): UploadedFile
    {
        $path = $this->tempFile('bin');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<int, UploadedFile>  $files
     * @param  array<string, mixed>  $fields
     */
    protected function uploadTo(array $headers, LegalCase $case, array $files, array $fields = []): TestResponse
    {
        return $this->as($headers)->post(
            "/api/v1/cases/{$case->uuid}/documents",
            ['files' => $files] + $fields + ['category' => 'pleading'],
            ['Accept' => 'application/json'],
        );
    }

    /**
     * Uploads one PDF and returns the document uuid.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $fields
     */
    protected function uploadOne(array $headers, LegalCase $case, array $fields = [], ?UploadedFile $file = null): string
    {
        return (string) $this->uploadTo($headers, $case, [$file ?? $this->pdfFile()], $fields)
            ->assertCreated()
            ->json('data.items.0.uuid');
    }

    /**
     * Request headers of a user, with cached guards dropped so switching
     * between stored headers of different users works.
     *
     * @param  array<string, string>  $headers
     */
    protected function as(array $headers): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($headers);
    }

    private function pngPath(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 255, 255, 255));
        imagefilledrectangle($image, 0, 0, (int) ($width / 2), (int) ($height / 2), (int) imagecolorallocate($image, 0, 0, 0));
        $path = $this->tempFile('png');
        imagepng($image, $path);

        return $path;
    }

    private function tempFile(string $extension): string
    {
        $base = tempnam(sys_get_temp_dir(), 'lwtest');
        @unlink($base);

        return $base.'.'.$extension;
    }
}

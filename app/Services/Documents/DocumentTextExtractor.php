<?php

namespace App\Services\Documents;

use App\Enums\OcrStatus;
use App\Models\DocumentVersion;
use App\Services\Documents\Ocr\OcrEngine;
use App\Services\Documents\Ocr\OcrUnavailableException;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser as PdfParser;
use Throwable;
use ZipArchive;

/**
 * Fills a version's searchable text:
 *   - images and scanned pages: OCR (English + Hindi by default);
 *   - PDFs: their text layer (a scanned PDF without one is "not supported"
 *     until a page renderer is configured, see KNOWN_ISSUES);
 *   - .docx and .txt: their text, without OCR.
 * Never throws: the outcome is recorded in ocr_status / ocr_error.
 */
class DocumentTextExtractor
{
    /** Longest text kept per version (characters). */
    private const MAX_TEXT = 500_000;

    /** Fewer letters or digits than this counts as "no text" for a PDF text layer. */
    private const MIN_PDF_TEXT = 20;

    public function __construct(
        private readonly DocumentFiles $files,
        private readonly OcrEngine $engine,
    ) {}

    public function extract(DocumentVersion $version): void
    {
        $version->update(['ocr_status' => OcrStatus::Processing, 'ocr_error' => null]);
        $languages = (string) config('legalworkspace.documents.ocr.languages', 'eng+hin');
        $temps = [];

        try {
            $scanPages = $this->files->ocrWorkPages($version);

            if ($scanPages !== [] || $version->isImage()) {
                $images = [];
                if ($scanPages !== []) {
                    foreach ($scanPages as $page) {
                        $images[] = $temps[] = $this->download($version->disk, $page);
                    }
                } else {
                    $images[] = $temps[] = $this->files->localCopy($version);
                }
                $result = $this->engine->recognize($images, $languages);
                $this->finish($version, $result->text, $this->engine->name(), $languages, $result->confidence);

                return;
            }

            $local = $temps[] = $this->files->localCopy($version);

            match ($version->extension) {
                'pdf' => $this->pdf($version, $local),
                'docx' => $this->finish($version, $this->docx($local), 'docx-text', null, null),
                'txt' => $this->finish($version, (string) file_get_contents($local), 'plain-text', null, null),
                default => $version->update(['ocr_status' => OcrStatus::NotSupported]),
            };
        } catch (OcrUnavailableException) {
            $version->update(['ocr_status' => OcrStatus::Unavailable, 'ocr_engine' => $this->engine->name(), 'ocr_error' => 'engine_unavailable']);
        } catch (Throwable $e) {
            report($e);
            $version->update(['ocr_status' => OcrStatus::Failed, 'ocr_error' => Str::limit(class_basename($e).': '.$e->getMessage(), 110, '')]);
        } finally {
            foreach ($temps as $temp) {
                @unlink($temp);
            }
            if ($version->ocr_status !== OcrStatus::Unavailable && $version->ocr_status !== OcrStatus::Failed) {
                $this->files->clearOcrWork($version);
            }
        }
    }

    private function pdf(DocumentVersion $version, string $path): void
    {
        $pdf = (new PdfParser)->parseFile($path);
        $version->page_count = count($pdf->getPages()) ?: null;
        $text = $pdf->getText();

        if (preg_match_all('/[\p{L}\p{N}]/u', $text) >= self::MIN_PDF_TEXT) {
            $this->finish($version, $text, 'pdf-text', null, null);

            return;
        }

        $version->forceFill(['ocr_status' => OcrStatus::NotSupported, 'ocr_error' => 'scanned_pdf_without_text'])->save();
    }

    private function docx(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return '';
        }
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        $xml = preg_replace('/<\/w:p>/', "\n", $xml) ?? $xml;

        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function finish(DocumentVersion $version, string $text, string $engine, ?string $languages, ?float $confidence): void
    {
        $text = $this->normalize($text);
        $version->forceFill([
            'ocr_status' => $text === '' ? OcrStatus::NoText : OcrStatus::Completed,
            'ocr_engine' => $engine,
            'ocr_languages' => $languages,
            'ocr_text' => $text === '' ? null : $text,
            'ocr_confidence' => $confidence,
            'ocr_error' => null,
            'ocr_completed_at' => now(),
        ])->save();
    }

    private function normalize(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = (string) preg_replace("/[ \t\x{00A0}]+/u", ' ', $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", str_replace(["\r\n", "\r"], "\n", $text));

        return mb_substr(trim($text), 0, self::MAX_TEXT);
    }

    private function download(string $disk, string $path): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'lwocr');
        file_put_contents($temp, $this->files->disk($disk)->get($path));

        return $temp;
    }
}

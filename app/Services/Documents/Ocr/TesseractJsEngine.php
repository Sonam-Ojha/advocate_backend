<?php

namespace App\Services\Documents\Ocr;

use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as SymfonyProcessException;

/**
 * Local OCR through backend/ocr/ocr.mjs (tesseract.js with the English and
 * Hindi data from npm). Free; nothing leaves the server. Needs Node.js and
 * "npm install" in backend/ocr.
 */
class TesseractJsEngine implements OcrEngine
{
    public function name(): string
    {
        return 'tesseract-js';
    }

    public function recognize(array $images, string $languages): OcrResult
    {
        $script = base_path('ocr/ocr.mjs');
        if (! is_file($script) || ! is_dir(base_path('ocr/node_modules/tesseract.js'))) {
            throw new OcrUnavailableException('The OCR helper is not installed (run npm install in backend/ocr).');
        }

        try {
            $result = Process::path(base_path('ocr'))
                ->timeout((int) config('legalworkspace.documents.ocr.timeout_seconds', 180))
                ->run([(string) config('legalworkspace.documents.ocr.node_binary', 'node'), $script, '--langs', $languages, ...$images]);
        } catch (SymfonyProcessException) {
            throw new OcrUnavailableException('The OCR program could not be started.');
        }

        if (! $result->successful()) {
            if (str_contains($result->errorOutput(), 'not recognized') || str_contains($result->errorOutput(), 'not found')) {
                throw new OcrUnavailableException('Node.js is not available for OCR.');
            }

            throw new RuntimeException('ocr_engine_error');
        }

        $data = json_decode($result->output(), true);
        if (! is_array($data) || ! isset($data['pages']) || ! is_array($data['pages'])) {
            throw new RuntimeException('ocr_bad_output');
        }

        $texts = array_map(fn (array $page) => (string) ($page['text'] ?? ''), $data['pages']);
        $confidences = array_filter(array_map(fn (array $page) => $page['confidence'] ?? null, $data['pages']), 'is_numeric');

        return new OcrResult(
            implode("\n\f\n", $texts),
            $confidences === [] ? null : round(array_sum($confidences) / count($confidences), 2),
        );
    }
}

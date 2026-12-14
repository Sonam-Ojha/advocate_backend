<?php

namespace App\Services\Documents\Ocr;

use Illuminate\Support\Facades\Process;
use RuntimeException;
use Symfony\Component\Process\Exception\RuntimeException as SymfonyProcessException;

/**
 * OCR with the Tesseract program (free, open source). Needs the eng and hin
 * language data installed with it. Recommended on production servers.
 */
class TesseractCliEngine implements OcrEngine
{
    public function name(): string
    {
        return 'tesseract';
    }

    public function recognize(array $images, string $languages): OcrResult
    {
        $binary = (string) config('legalworkspace.documents.ocr.tesseract_binary', 'tesseract');
        $texts = [];

        foreach ($images as $image) {
            try {
                $result = Process::timeout((int) config('legalworkspace.documents.ocr.timeout_seconds', 180))
                    ->run([$binary, $image, 'stdout', '-l', $languages]);
            } catch (SymfonyProcessException) {
                throw new OcrUnavailableException('The OCR program could not be started.');
            }

            if (! $result->successful()) {
                $error = $result->errorOutput();
                if (str_contains($error, 'not recognized') || str_contains($error, 'not found') || str_contains($error, 'Failed loading language')) {
                    throw new OcrUnavailableException('Tesseract or its language data is not installed.');
                }

                throw new RuntimeException('ocr_engine_error');
            }
            $texts[] = $result->output();
        }

        return new OcrResult(implode("\n\f\n", $texts), null);
    }
}

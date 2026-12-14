<?php

namespace App\Services\Documents\Ocr;

/** DOCUMENTS_OCR_ENGINE=none: images are stored without recognized text. */
class NullOcrEngine implements OcrEngine
{
    public function name(): string
    {
        return 'none';
    }

    public function recognize(array $images, string $languages): OcrResult
    {
        throw new OcrUnavailableException('OCR is switched off (DOCUMENTS_OCR_ENGINE=none).');
    }
}

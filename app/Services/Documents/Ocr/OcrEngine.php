<?php

namespace App\Services\Documents\Ocr;

/**
 * Reads text from page images, locally. Engines: "tesseract-js" (Node helper
 * in backend/ocr), "tesseract" (the Tesseract program) and "none".
 * Throw OcrUnavailableException when the engine is not installed.
 */
interface OcrEngine
{
    public function name(): string;

    /**
     * @param  array<int, string>  $images  local file paths, in page order
     * @param  string  $languages  Tesseract language codes joined by "+", e.g. "eng+hin"
     */
    public function recognize(array $images, string $languages): OcrResult;
}

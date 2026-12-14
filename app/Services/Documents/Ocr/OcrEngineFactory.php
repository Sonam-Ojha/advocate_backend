<?php

namespace App\Services\Documents\Ocr;

/** Resolves DOCUMENTS_OCR_ENGINE. */
class OcrEngineFactory
{
    /** @var array<string, class-string<OcrEngine>> */
    public const ENGINES = [
        'tesseract-js' => TesseractJsEngine::class,
        'tesseract' => TesseractCliEngine::class,
        'none' => NullOcrEngine::class,
    ];

    public static function make(?string $engine = null): OcrEngine
    {
        $engine ??= (string) config('legalworkspace.documents.ocr.engine', 'none');

        return app(self::ENGINES[$engine] ?? NullOcrEngine::class);
    }
}

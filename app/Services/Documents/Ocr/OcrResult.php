<?php

namespace App\Services\Documents\Ocr;

/** Text recognized on one or more page images. */
final readonly class OcrResult
{
    public function __construct(
        public string $text,
        public ?float $confidence,
    ) {}
}

<?php

namespace Tests\Support;

use App\Services\Documents\Ocr\OcrEngine;
use App\Services\Documents\Ocr\OcrResult;
use App\Services\Documents\Ocr\OcrUnavailableException;
use RuntimeException;

/**
 * OCR stand-in for tests: returns fixed text (or fails on demand) and records
 * what it was asked to read. The real engines are covered separately.
 */
class FakeOcrEngine implements OcrEngine
{
    /** @var array<int, array{images: int, languages: string, sizes: array<int, array{0: int, 1: int}>}> */
    public array $calls = [];

    public function __construct(
        public string $text = "Vakalatnama\nवकालतनामा",
        public ?float $confidence = 91.5,
        public ?string $fail = null,
    ) {}

    public function name(): string
    {
        return 'fake-ocr';
    }

    public function recognize(array $images, string $languages): OcrResult
    {
        $this->calls[] = [
            'images' => count($images),
            'languages' => $languages,
            'sizes' => array_map(function (string $path) {
                $size = @getimagesize($path);

                return $size === false ? [0, 0] : [$size[0], $size[1]];
            }, $images),
        ];

        return match ($this->fail) {
            'unavailable' => throw new OcrUnavailableException('not installed'),
            'error' => throw new RuntimeException('engine crashed'),
            default => new OcrResult($this->text, $this->confidence),
        };
    }
}

<?php

namespace App\Services\Documents;

use FPDF;
use GdImage;
use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Turns scanned or chosen page images into one document: each page is turned
 * upright (camera EXIF orientation), rotated and cropped as the person chose
 * in the app, scaled to a sensible size, and either combined into an A4 PDF
 * or kept as a single JPEG. Everything runs locally with GD and FPDF.
 */
class DocumentScanner
{
    /** Longest side of a processed page (about A4 at 240 dpi). */
    private const MAX_EDGE = 2800;

    private const JPEG_QUALITY = 85;

    /**
     * Crops are relative to the page after rotation (what the user sees in the crop screen).
     * The returned paths are temporary files; the caller deletes them with cleanup().
     *
     * @param  array<int, UploadedFile>  $pages
     * @param  array<int, array{x: float, y: float, width: float, height: float}|null>  $crops  normalized 0..1
     * @param  array<int, int>  $rotations  0, 90, 180 or 270 (clockwise)
     * @return array{file: string, pages: array<int, string>, page_count: int, width: int|null, height: int|null}
     */
    public function build(array $pages, array $crops, array $rotations, string $format): array
    {
        $processed = [];
        try {
            foreach (array_values($pages) as $i => $page) {
                $processed[] = $this->processPage($page, $crops[$i] ?? null, (int) ($rotations[$i] ?? 0));
            }

            if ($format === 'image') {
                [$width, $height] = getimagesize($processed[0]) ?: [null, null];

                return ['file' => $processed[0], 'pages' => $processed, 'page_count' => 1, 'width' => $width, 'height' => $height];
            }

            return ['file' => $this->toPdf($processed), 'pages' => $processed, 'page_count' => count($processed), 'width' => null, 'height' => null];
        } catch (\Throwable $e) {
            $this->cleanup(['file' => null, 'pages' => $processed]);

            throw $e;
        }
    }

    /**
     * @param  array{file: string|null, pages: array<int, string>}  $result
     */
    public function cleanup(array $result): void
    {
        foreach (array_unique(array_filter([$result['file'] ?? null, ...$result['pages']])) as $path) {
            @unlink($path);
        }
    }

    /**
     * @param  array{x: float, y: float, width: float, height: float}|null  $crop
     */
    private function processPage(UploadedFile $page, ?array $crop, int $rotation): string
    {
        $image = @imagecreatefromstring((string) file_get_contents((string) $page->getRealPath()));
        if (! $image instanceof GdImage) {
            throw new RuntimeException('unreadable_image');
        }

        $image = $this->upright($image, (string) $page->getRealPath(), (string) $page->getMimeType());

        if (in_array($rotation, [90, 180, 270], true)) {
            // GD rotates anticlockwise; the apps send clockwise degrees.
            $rotated = imagerotate($image, 360 - $rotation, 0);
            if ($rotated instanceof GdImage) {
                $image = $rotated;
            }
        }

        if ($crop !== null) {
            $w = imagesx($image);
            $h = imagesy($image);
            $x = (int) round(max(0, min(1, $crop['x'])) * $w);
            $y = (int) round(max(0, min(1, $crop['y'])) * $h);
            $cw = (int) round(max(0, min(1, $crop['width'])) * $w);
            $ch = (int) round(max(0, min(1, $crop['height'])) * $h);
            $cw = min($cw, $w - $x);
            $ch = min($ch, $h - $y);
            if ($cw >= 16 && $ch >= 16) {
                $cropped = imagecrop($image, ['x' => $x, 'y' => $y, 'width' => $cw, 'height' => $ch]);
                if ($cropped instanceof GdImage) {
                    $image = $cropped;
                }
            }
        }

        $image = $this->fit($image);

        // Flatten transparency onto white (PNG/WebP with alpha) before JPEG.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));

        $path = self::tempPath('lwscan', 'jpg');
        imagejpeg($flat, $path, self::JPEG_QUALITY);

        return $path;
    }

    /** Applies the camera's EXIF orientation so the page is upright. */
    private function upright(GdImage $image, string $path, string $mime): GdImage
    {
        if ($mime !== 'image/jpeg' || ! function_exists('exif_read_data')) {
            return $image;
        }
        $orientation = (int) (@exif_read_data($path)['Orientation'] ?? 1);
        $angle = match ($orientation) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    /** Scales the page down so its longest edge is at most MAX_EDGE pixels. */
    private function fit(GdImage $image): GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $longest = max($w, $h);
        if ($longest <= self::MAX_EDGE) {
            return $image;
        }
        $scale = self::MAX_EDGE / $longest;
        $scaled = imagescale($image, (int) round($w * $scale), (int) round($h * $scale), IMG_BICUBIC);

        return $scaled instanceof GdImage ? $scaled : $image;
    }

    /**
     * @param  array<int, string>  $images  processed JPEG pages
     */
    private function toPdf(array $images): string
    {
        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetAutoPageBreak(false);
        $pdf->SetCreator('Document scanner');
        $margin = 6.0;

        foreach ($images as $image) {
            [$pw, $ph] = getimagesize($image) ?: [1, 1];
            $landscape = $pw > $ph;
            $pdf->AddPage($landscape ? 'L' : 'P');
            $pageW = $landscape ? 297.0 : 210.0;
            $pageH = $landscape ? 210.0 : 297.0;
            $scale = min(($pageW - 2 * $margin) / $pw, ($pageH - 2 * $margin) / $ph);
            $w = $pw * $scale;
            $h = $ph * $scale;
            $pdf->Image($image, ($pageW - $w) / 2, ($pageH - $h) / 2, $w, $h, 'JPG');
        }

        $path = self::tempPath('lwpdf', 'pdf');
        $pdf->Output('F', $path);

        return $path;
    }

    /** A new, unused temporary path with an extension (FPDF and GD pick the format from it). */
    private static function tempPath(string $prefix, string $extension): string
    {
        $base = (string) tempnam(sys_get_temp_dir(), $prefix);
        @unlink($base);

        return $base.'.'.$extension;
    }
}

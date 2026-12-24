<?php

namespace App\Services\Documents;

use App\Enums\DocumentSource;
use App\Enums\OcrStatus;
use App\Jobs\ExtractDocumentText;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\User;
use App\Support\Api\ApiResponse;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Stores and serves document files on the private documents disk.
 *
 * Paths are generated ({practice}/{case}/{document}/{version}.{ext}); the
 * uploaded file name is kept only as metadata. Files are streamed through the
 * API after the access check, with no-store caching and nosniff, never via a
 * public URL.
 */
class DocumentFiles
{
    /** Text and spreadsheets are read without OCR, legacy Office files not at all. */
    private const NO_TEXT_TYPES = ['doc', 'xls', 'xlsx'];

    public function disk(?string $name = null): Filesystem
    {
        return Storage::disk($name ?? (string) config('legalworkspace.documents.disk'));
    }

    /**
     * Adds a version from an upload or a file built by the API and makes it current.
     *
     * @param  array{page_count?: int|null, width?: int|null, height?: int|null, ocr_pages?: array<int, string>, ocr_text?: string|null}  $meta
     */
    public function addVersion(
        Document $document,
        UploadedFile|string $file,
        string $originalName,
        DocumentSource $source,
        User $actor,
        array $meta = [],
    ): DocumentVersion {
        $localPath = $file instanceof UploadedFile ? (string) $file->getRealPath() : $file;
        $extension = mb_strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $mime = $file instanceof UploadedFile ? (string) $file->getMimeType() : (string) mime_content_type($localPath);
        $diskName = (string) config('legalworkspace.documents.disk');
        $uuid = (string) Str::uuid();

        $document->loadMissing('legalCase.organization');
        $path = sprintf('%s/%s/%s/%s.%s',
            $document->legalCase->organization->uuid,
            $document->legalCase->uuid,
            $document->uuid,
            $uuid,
            $extension,
        );

        $stream = fopen($localPath, 'rb');
        try {
            $this->disk($diskName)->writeStream($path, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $width = $meta['width'] ?? null;
        $height = $meta['height'] ?? null;
        if ($width === null && str_starts_with($mime, 'image/')) {
            $size = @getimagesize($localPath);
            [$width, $height] = $size === false ? [null, null] : [$size[0], $size[1]];
        }

        $version = DB::transaction(function () use ($document, $uuid, $source, $diskName, $path, $originalName, $mime, $extension, $localPath, $meta, $width, $height, $actor) {
            $next = (int) $document->versions()->lockForUpdate()->max('version_number') + 1;

            $version = $document->versions()->forceCreate([
                'uuid' => $uuid,
                'version_number' => $next,
                'source' => $source,
                'disk' => $diskName,
                'path' => $path,
                'original_name' => mb_substr($originalName, 0, 255),
                'mime_type' => $mime,
                'extension' => $extension,
                'size_bytes' => (int) filesize($localPath),
                'checksum_sha256' => (string) hash_file('sha256', $localPath),
                'page_count' => $meta['page_count'] ?? null,
                'width' => $width,
                'height' => $height,
                'ocr_status' => in_array($extension, self::NO_TEXT_TYPES, true) ? OcrStatus::NotSupported : OcrStatus::Pending,
                'uploaded_by' => $actor->id,
            ]);

            $document->forceFill(['current_version_id' => $version->id])->save();

            return $version;
        });

        // Page images of a scan are kept briefly for OCR (the PDF itself has no text layer).
        foreach ($meta['ocr_pages'] ?? [] as $index => $pagePath) {
            $this->disk($diskName)->put($this->ocrWorkPath($version, $index), (string) file_get_contents($pagePath));
        }

        if ($version->ocr_status === OcrStatus::Pending) {
            ExtractDocumentText::dispatch($version->id)->afterCommit();
        }

        return $version;
    }

    /** Copies an earlier version into a new current version (history stays linear). */
    public function restoreVersion(Document $document, DocumentVersion $old, User $actor): DocumentVersion
    {
        $temp = $this->localCopy($old);
        try {
            $version = $this->addVersion($document, $temp, $old->original_name, DocumentSource::Restore, $actor, [
                'page_count' => $old->page_count, 'width' => $old->width, 'height' => $old->height,
            ]);
            // The text is the same as the old version's: reuse it instead of running OCR again.
            if ($old->ocr_status->isFinal() && $old->ocr_status !== OcrStatus::Failed) {
                $version->update($old->only(['ocr_status', 'ocr_engine', 'ocr_languages', 'ocr_text', 'ocr_confidence', 'ocr_error', 'ocr_completed_at']));
            }

            return $version;
        } finally {
            @unlink($temp);
        }
    }

    /** A temporary local copy of a stored file (works for S3 too). The caller deletes it. */
    public function localCopy(DocumentVersion $version): string
    {
        $temp = tempnam(sys_get_temp_dir(), 'lwdoc');
        $in = $this->disk($version->disk)->readStream($version->path);
        $out = fopen($temp, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($out);
        if (is_resource($in)) {
            fclose($in);
        }

        return $temp;
    }

    public function ocrWorkPath(DocumentVersion $version, int $page): string
    {
        return sprintf('_ocr-work/%s/page-%03d.jpg', $version->uuid, $page);
    }

    /** @return array<int, string> stored page images waiting for OCR */
    public function ocrWorkPages(DocumentVersion $version): array
    {
        $disk = $this->disk($version->disk);
        $files = $disk->files('_ocr-work/'.$version->uuid);
        sort($files);

        return $files;
    }

    public function clearOcrWork(DocumentVersion $version): void
    {
        $this->disk($version->disk)->deleteDirectory('_ocr-work/'.$version->uuid);
    }

    /**
     * Streams a version: "inline" for previews, "attachment" for downloads. A file missing from the disk (a copy of the
     * database without its files, or a lost file) is a plain 404, not a server error.
     */
    public function response(DocumentVersion $version, string $downloadName, bool $inline): StreamedResponse
    {
        $disposition = $inline ? 'inline' : 'attachment';

        if (! $this->disk($version->disk)->exists($version->path)) {
            throw new HttpResponseException(ApiResponse::error(__('documents.file_missing'), 'file_missing', 404));
        }

        return $this->disk($version->disk)->response($version->path, $downloadName, [
            'Content-Type' => $version->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], $disposition);
    }

    /** "Title.pdf" from the document title and the version's extension (safe characters only). */
    public function downloadName(Document $document, DocumentVersion $version): string
    {
        $base = trim((string) preg_replace('/[^\p{L}\p{N}\p{M} ._()-]+/u', '', $document->title));
        $base = $base === '' ? 'document' : mb_substr($base, 0, 120);

        return str_ends_with(mb_strtolower($base), '.'.$version->extension) ? $base : $base.'.'.$version->extension;
    }
}

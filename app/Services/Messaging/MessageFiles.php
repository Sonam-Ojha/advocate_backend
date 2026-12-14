<?php

namespace App\Services\Messaging;

use App\Rules\ChatFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private storage for chat attachments, group photos and community files (Phase 14). Files are
 * stored under a random name on the private disk and only ever streamed by the API after the
 * access check (no-store, nosniff); a storage path or public URL is never returned.
 */
class MessageFiles
{
    public function diskName(): string
    {
        return (string) config('legalworkspace.messaging.disk');
    }

    public function disk(?string $name = null): Filesystem
    {
        return Storage::disk($name ?? $this->diskName());
    }

    /**
     * @return array{kind: string, original_name: string, disk: string, path: string, extension: string, mime_type: string, size_bytes: int}
     */
    public function store(UploadedFile $file, string $folder): array
    {
        $extension = mb_strtolower($file->getClientOriginalExtension());
        $path = $folder.'/'.Str::uuid()->toString().'.'.$extension;
        $this->disk()->put($path, (string) file_get_contents((string) $file->getRealPath()));

        return [
            'kind' => ChatFile::kindOf($extension),
            'original_name' => $this->safeName($file->getClientOriginalName(), $extension),
            'disk' => $this->diskName(),
            'path' => $path,
            'extension' => $extension,
            'mime_type' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(),
        ];
    }

    /** Copies a stored file (forwarding); returns the new path. */
    public function copy(string $disk, string $path, string $folder, string $extension): string
    {
        $new = $folder.'/'.Str::uuid()->toString().'.'.$extension;
        $this->disk()->put($new, (string) $this->disk($disk)->get($path));

        return $new;
    }

    public function delete(?string $disk, ?string $path): void
    {
        if ($disk !== null && $path !== null) {
            $this->disk($disk)->delete($path);
        }
    }

    public function response(string $disk, string $path, string $mime, string $name, bool $inline): StreamedResponse
    {
        return $this->disk($disk)->response($path, $name, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], $inline ? 'inline' : 'attachment');
    }

    /** A download name with safe characters only, keeping the real extension. */
    public function safeName(string $original, string $extension): string
    {
        $base = pathinfo($original, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN ._()-]+/u', '_', $base), ' ._') ?: 'file';

        return mb_substr($base, 0, 120).'.'.$extension;
    }
}

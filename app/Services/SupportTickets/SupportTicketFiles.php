<?php

namespace App\Services\SupportTickets;

use App\Models\SupportTicket;
use App\Models\SupportTicketAttachment;
use App\Models\SupportTicketMessage;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private storage of support ticket attachments (Phase 16, group C): disk `legalworkspace.content.support.disk` (`support`
 * by default, or s3), random file names, files validated by App\Rules\SupportFile and only ever streamed by the API after the
 * access check (no-store, nosniff). A storage path or public URL is never returned.
 */
class SupportTicketFiles
{
    public function diskName(): string
    {
        return (string) config('legalworkspace.content.support.disk', 'support');
    }

    public function disk(?string $name = null): Filesystem
    {
        return Storage::disk($name ?? $this->diskName());
    }

    public function store(SupportTicket $ticket, SupportTicketMessage $message, UploadedFile $file, User $by): SupportTicketAttachment
    {
        $extension = mb_strtolower($file->getClientOriginalExtension());
        $path = 'tickets/'.$ticket->uuid.'/'.Str::uuid()->toString().'.'.$extension;
        $this->disk()->put($path, (string) file_get_contents((string) $file->getRealPath()));

        return SupportTicketAttachment::query()->create([
            'support_ticket_id' => $ticket->id,
            'support_ticket_message_id' => $message->id,
            'uploaded_by' => $by->id,
            'disk' => $this->diskName(),
            'path' => $path,
            'original_name' => $this->safeName($file->getClientOriginalName(), $extension),
            'extension' => $extension,
            'mime_type' => (string) $file->getMimeType(),
            'size_bytes' => (int) $file->getSize(),
        ]);
    }

    public function response(SupportTicketAttachment $attachment, bool $inline): StreamedResponse
    {
        return $this->disk($attachment->disk)->response($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Referrer-Policy' => 'no-referrer',
        ], $inline ? 'inline' : 'attachment');
    }

    private function safeName(string $original, string $extension): string
    {
        $base = pathinfo($original, PATHINFO_FILENAME);
        $base = trim((string) preg_replace('/[^\pL\pN ._()-]+/u', '_', $base), ' ._') ?: 'file';

        return mb_substr($base, 0, 120).'.'.$extension;
    }
}

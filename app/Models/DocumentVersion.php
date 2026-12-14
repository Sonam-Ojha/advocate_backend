<?php

namespace App\Models;

use App\Enums\DocumentSource;
use App\Enums\OcrStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One stored file of a document. The storage path and OCR text never leave the API in lists. */
#[Fillable([
    'version_number', 'source', 'disk', 'path', 'original_name', 'mime_type', 'extension',
    'size_bytes', 'checksum_sha256', 'page_count', 'width', 'height', 'ocr_status', 'ocr_engine',
    'ocr_languages', 'ocr_text', 'ocr_confidence', 'ocr_error', 'ocr_completed_at', 'uploaded_by',
])]
#[Hidden(['id', 'document_id', 'disk', 'path', 'uploaded_by', 'ocr_text'])]
class DocumentVersion extends Model
{
    use HasUuids;

    /** Types the browsers and apps can show inline. */
    public const PREVIEWABLE = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source' => DocumentSource::class,
            'ocr_status' => OcrStatus::class,
            'size_bytes' => 'integer',
            'version_number' => 'integer',
            'page_count' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'ocr_confidence' => 'float',
            'ocr_completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isPreviewable(): bool
    {
        return in_array($this->mime_type, self::PREVIEWABLE, true);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }
}

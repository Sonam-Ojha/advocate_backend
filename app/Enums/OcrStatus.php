<?php

namespace App\Enums;

/** Text extraction state of a document version. */
enum OcrStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    /** Recognition ran but found no text. */
    case NoText = 'no_text';
    case Failed = 'failed';
    /** No OCR engine is configured (DOCUMENTS_OCR_ENGINE=none or engine missing). */
    case Unavailable = 'unavailable';
    /** The file type cannot be read (e.g. legacy .doc, spreadsheets, a scanned PDF without a page renderer). */
    case NotSupported = 'not_supported';

    public function isFinal(): bool
    {
        return ! in_array($this, [self::Pending, self::Processing], true);
    }
}

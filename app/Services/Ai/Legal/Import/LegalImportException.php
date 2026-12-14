<?php

namespace App\Services\Ai\Legal\Import;

use RuntimeException;

/**
 * Why one item (or a whole run) could not be imported. Only the stable code is
 * stored and shown; the apps translate it (`ai.library.errors.<code>`).
 */
class LegalImportException extends RuntimeException
{
    public const SOURCE_UNREACHABLE = 'source_unreachable';

    public const NOTHING_FOUND = 'nothing_found';

    public const METADATA_INVALID = 'metadata_invalid';

    public const PDF_MISSING = 'pdf_missing';

    public const PDF_UNREADABLE = 'pdf_unreadable';

    public const TEXT_TOO_SHORT = 'text_too_short';

    public const TEXT_MISMATCH = 'text_mismatch';

    public const INVALID = 'invalid';

    public const EMBEDDINGS_UNAVAILABLE = 'embeddings_unavailable';

    public const CODES = [
        self::SOURCE_UNREACHABLE, self::NOTHING_FOUND, self::METADATA_INVALID, self::PDF_MISSING, self::PDF_UNREADABLE,
        self::TEXT_TOO_SHORT, self::TEXT_MISMATCH, self::INVALID, self::EMBEDDINGS_UNAVAILABLE,
    ];

    public function __construct(public readonly string $errorCode, ?string $detail = null)
    {
        parent::__construct($detail !== null ? "{$errorCode}: {$detail}" : $errorCode);
    }
}

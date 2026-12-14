<?php

namespace App\Jobs;

use App\Models\DocumentVersion;
use App\Services\Documents\DocumentTextExtractor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads a new document version's text (OCR or text layer) in the background. */
class ExtractDocumentText implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly int $versionId)
    {
        $this->timeout = (int) config('legalworkspace.documents.ocr.timeout_seconds', 180) + 60;
    }

    public function handle(DocumentTextExtractor $extractor): void
    {
        $version = DocumentVersion::query()->find($this->versionId);

        if ($version !== null) {
            $extractor->extract($version);
            // Phase 10: passages and embeddings for the legal assistant.
            IndexDocumentForAi::dispatch($version->document_id);
        }
    }
}

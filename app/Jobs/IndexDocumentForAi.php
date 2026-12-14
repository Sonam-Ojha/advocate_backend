<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\Ai\DocumentIndex;
use App\Services\Features\FeatureGate;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Splits a document's extracted text into passages and adds local embeddings
 * when the embedding model is available (Phase 10). Runs after text
 * extraction; the assistant also indexes on demand, so a failure here only
 * delays semantic search.
 */
class IndexDocumentForAi implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $documentId) {}

    public function handle(DocumentIndex $index): void
    {
        if (! app(FeatureGate::class)->globallyEnabled('ai_assistant')) {
            return;
        }
        $document = Document::query()->find($this->documentId);
        if ($document !== null && $document->archived_at === null) {
            $index->ensure($document, ['user_id' => $document->uploaded_by, 'case_id' => $document->case_id]);
        }
    }
}

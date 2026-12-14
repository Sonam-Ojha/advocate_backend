<?php

namespace App\Jobs;

use App\Models\LegalSource;
use App\Services\Ai\Legal\LegalLibraryIndex;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Splits a library entry's imported text into passages and adds local
 * embeddings when the embedding model is available. A failure only delays
 * semantic search: the entry stays "not indexed" and can be re-indexed.
 */
class IndexLegalSource implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $sourceId) {}

    public function handle(LegalLibraryIndex $index): void
    {
        $source = LegalSource::query()->find($this->sourceId);
        if ($source !== null) {
            $index->ensure($source);
        }
    }
}

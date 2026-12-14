<?php

namespace App\Services\Ai;

use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\DocumentVersion;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Passages of documents' extracted text and their embeddings (Phase 10).
 * Callers pass only documents the user may open (DocumentAccess); this class
 * never decides access. Search is semantic when the embedding model answers
 * and keyword-based otherwise.
 */
class DocumentIndex
{
    public function __construct(private readonly AiEmbeddings $embeddings) {}

    /** The text of the document's current version, or null when there is none (yet). */
    public function text(Document $document): ?string
    {
        $version = $this->currentVersion($document);
        $text = $version !== null ? trim((string) $version->ocr_text) : '';

        return $text !== '' ? $text : null;
    }

    /**
     * Makes sure the document's current version is split into passages, and
     * adds embeddings when they are missing and available.
     */
    public function ensure(Document $document, array $audit = []): void
    {
        $version = $this->currentVersion($document);
        $text = $version !== null ? trim((string) $version->ocr_text) : '';
        if ($version === null || $text === '') {
            DocumentChunk::query()->where('document_id', $document->id)->delete();

            return;
        }

        $existing = DocumentChunk::query()->where('document_id', $document->id)->where('document_version_id', $version->id)->exists();
        if (! $existing) {
            DB::transaction(function () use ($document, $version, $text) {
                DocumentChunk::query()->where('document_id', $document->id)->delete();
                $now = now();
                foreach (array_chunk($this->split($text), 100, true) as $batch) {
                    DocumentChunk::query()->insert(array_map(fn (string $content, int $position) => [
                        'document_id' => $document->id,
                        'document_version_id' => $version->id,
                        'position' => $position,
                        'content' => $content,
                        'created_at' => $now,
                    ], $batch, array_keys($batch)));
                }
            });
        }

        $this->embedMissing($document, $version, $audit);
    }

    /**
     * The passages most relevant to the question, best first.
     *
     * @param  Collection<int, Document>  $documents  documents the user may open
     * @return array{mode: string, passages: list<array{document: Document, chunk: DocumentChunk, score: float}>}
     */
    public function search(Collection $documents, string $question, int $limit, array $audit = []): array
    {
        if ($documents->isEmpty()) {
            return ['mode' => 'none', 'passages' => []];
        }
        foreach ($documents as $document) {
            $this->ensure($document, $audit + ['document_id' => $document->id]);
        }

        $versions = $documents->mapWithKeys(fn (Document $d) => [$d->id => $d->current_version_id])->filter();
        $chunks = DocumentChunk::query()
            ->whereIn('document_id', $versions->keys())
            ->get()
            ->filter(fn (DocumentChunk $c) => (int) $versions[$c->document_id] === (int) $c->document_version_id)
            ->values();
        if ($chunks->isEmpty()) {
            return ['mode' => 'none', 'passages' => []];
        }

        $byId = $documents->keyBy('id');
        $embedded = trim($question) !== '' && $chunks->every(fn (DocumentChunk $c) => $c->embedding !== null);
        $query = $embedded ? $this->embeddings->embed(['search_query: '.$question], $audit) : null;
        $mode = 'keyword';
        if ($query !== null) {
            $mode = 'semantic';
            $scored = $chunks->map(fn (DocumentChunk $c) => [$c, AiEmbeddings::cosine($query[0], $c->vector() ?? [])]);
        } else {
            $terms = self::terms($question);
            $scored = $chunks->map(fn (DocumentChunk $c) => [$c, self::keywordScore($terms, $c->content)]);
        }

        $passages = $scored
            ->sortByDesc(fn (array $pair) => $pair[1])
            ->filter(fn (array $pair) => $mode === 'semantic' || $pair[1] > 0)
            ->take($limit)
            ->map(fn (array $pair) => ['document' => $byId[$pair[0]->document_id], 'chunk' => $pair[0], 'score' => round($pair[1], 4)])
            ->values()
            ->all();

        return ['mode' => $mode, 'passages' => $passages];
    }

    /** @return list<string> passages of about chunk_characters with overlap, cut at whitespace */
    public function split(string $text): array
    {
        $size = max(300, (int) config('legalworkspace.ai.embeddings.chunk_characters', 1200));
        $overlap = min($size - 100, max(0, (int) config('legalworkspace.ai.embeddings.chunk_overlap', 200)));
        $max = max(1, (int) config('legalworkspace.ai.embeddings.max_chunks_per_document', 400));
        $text = trim((string) preg_replace("/[ \t]+/u", ' ', str_replace("\r", '', $text)));
        $length = mb_strlen($text);
        $chunks = [];
        $start = 0;
        while ($start < $length && count($chunks) < $max) {
            $end = min($length, $start + $size);
            if ($end < $length) {
                $window = mb_substr($text, $start, $end - $start);
                $cut = max(mb_strrpos($window, "\n") ?: 0, mb_strrpos($window, ' ') ?: 0);
                if ($cut > $size / 2) {
                    $end = $start + $cut;
                }
            }
            $piece = trim(mb_substr($text, $start, $end - $start));
            if ($piece !== '') {
                $chunks[] = $piece;
            }
            if ($end >= $length) {
                break;
            }
            $start = max($start + 1, $end - $overlap);
        }

        return $chunks;
    }

    /** @return list<string> lower-case words of 3+ letters (any script), without common words */
    public static function terms(string $text): array
    {
        preg_match_all('/[\p{L}\p{M}\p{N}]{3,}/u', mb_strtolower($text), $m);
        $stop = ['the', 'and', 'for', 'with', 'what', 'which', 'this', 'that', 'from', 'are', 'was', 'were', 'has', 'have', 'does', 'can', 'how', 'who', 'when', 'where', 'why', 'about', 'there', 'their', 'into', 'please', 'tell', 'give', 'document', 'case', 'क्या', 'है', 'में', 'और', 'की', 'के', 'को', 'से', 'यह', 'कौन', 'कैसे', 'बताइए', 'बताएं'];

        return array_values(array_unique(array_diff($m[0], $stop)));
    }

    /** @param  list<string>  $terms */
    public static function keywordScore(array $terms, string $content): float
    {
        if ($terms === []) {
            return 0.0;
        }
        $haystack = mb_strtolower($content);
        $score = 0.0;
        foreach ($terms as $term) {
            $count = mb_substr_count($haystack, $term);
            if ($count > 0) {
                $score += 1 + log(1 + $count);
            }
        }

        return $score / count($terms);
    }

    private function embedMissing(Document $document, DocumentVersion $version, array $audit): void
    {
        // Vectors of another embedding model cannot be compared: rebuild them.
        DocumentChunk::query()
            ->where('document_id', $document->id)
            ->whereNotNull('embedding')
            ->where('embedding_model', '<>', $this->embeddings->model())
            ->update(['embedding' => null, 'embedding_model' => null]);

        $missing = DocumentChunk::query()
            ->where('document_id', $document->id)
            ->where('document_version_id', $version->id)
            ->whereNull('embedding')
            ->orderBy('position')
            ->get(['id', 'content']);
        if ($missing->isEmpty() || ! $this->embeddings->available()) {
            return;
        }

        $model = $this->embeddings->model();
        foreach ($missing->chunk(max(1, (int) config('legalworkspace.ai.embeddings.batch_size', 32))) as $batch) {
            $vectors = $this->embeddings->embed(
                $batch->map(fn (DocumentChunk $c) => 'search_document: '.$c->content)->values()->all(),
                $audit + ['document_id' => $document->id, 'case_id' => $document->case_id],
            );
            if ($vectors === null) {
                return;
            }
            foreach ($batch->values() as $i => $chunk) {
                DocumentChunk::query()->whereKey($chunk->id)->update([
                    'embedding' => json_encode(array_map(fn ($f) => round($f, 6), $vectors[$i])),
                    'embedding_model' => $model,
                ]);
            }
        }
    }

    private function currentVersion(Document $document): ?DocumentVersion
    {
        if ($document->current_version_id === null) {
            return null;
        }

        return $document->relationLoaded('currentVersion') && $document->currentVersion?->id === $document->current_version_id
            ? $document->currentVersion
            : DocumentVersion::query()->find($document->current_version_id);
    }
}

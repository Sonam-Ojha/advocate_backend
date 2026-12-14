<?php

namespace App\Services\Ai\Legal;

use App\Models\LegalSource;
use App\Models\LegalSourceChunk;
use App\Models\LegalSourceSection;
use App\Services\Ai\AiEmbeddings;
use App\Services\Ai\DocumentIndex;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Retrieval over the legal reference library (RAG): the imported text of acts
 * (by section) and judgments is split into passages with local embeddings
 * (Ollama, as for documents); a question is answered from the passages that
 * match it best. Only entries with imported text are indexed, so a passage
 * always comes from a real, sourced text. When the embedding model is not
 * available the search falls back to keyword ranking; when nothing matches
 * well enough it returns nothing rather than something unrelated.
 */
class LegalLibraryIndex
{
    public function __construct(
        private readonly AiEmbeddings $embeddings,
        private readonly DocumentIndex $splitter,
        private readonly LegalQueryTranslator $translator,
    ) {}

    /** Splits the entry into passages (once per version) and adds missing embeddings. */
    public function ensure(LegalSource $source): void
    {
        if (! $source->hasText()) {
            LegalSourceChunk::query()->where('legal_source_id', $source->id)->delete();

            return;
        }

        if (! LegalSourceChunk::query()->where('legal_source_id', $source->id)->exists()) {
            $rows = $this->passages($source);
            DB::transaction(function () use ($rows) {
                foreach (array_chunk($rows, 100) as $batch) {
                    LegalSourceChunk::query()->insert($batch);
                }
            });
        }

        $this->embedMissing($source);
    }

    /** @return array{sources: int, indexed: int, passages: int, embedded: int, embedding_model: string, embeddings_available: bool} */
    public function stats(): array
    {
        $withText = LegalSource::query()->where('text_status', LegalSource::TEXT_IMPORTED);

        return [
            'sources' => (clone $withText)->count(),
            'indexed' => (clone $withText)->whereNotNull('indexed_at')->count(),
            'passages' => LegalSourceChunk::query()->count(),
            'embedded' => LegalSourceChunk::query()->whereNotNull('embedding')->where('embedding_model', $this->embeddings->model())->count(),
            'embedding_model' => $this->embeddings->model(),
            'embeddings_available' => $this->embeddings->available(),
        ];
    }

    /** @return Builder<LegalSource> entries whose passages or embeddings are missing */
    public function pending(): Builder
    {
        return LegalSource::query()->where('text_status', LegalSource::TEXT_IMPORTED)->whereNull('indexed_at');
    }

    /**
     * The library passages most relevant to the question, best first.
     *
     * @param  array{user_id?: ?int, conversation_id?: ?int}  $audit
     * @return array{mode: string, passages: list<array{source: LegalSource, section: ?LegalSourceSection, content: string, score: float}>}
     */
    public function search(string $question, int $limit, array $audit = []): array
    {
        $question = trim($question);
        if ($question === '' || $limit < 1 || ! LegalSourceChunk::query()->exists()) {
            return ['mode' => 'none', 'passages' => []];
        }

        $english = $this->translator->toEnglish($question, $audit);
        $model = $this->embeddings->model();
        $embedded = LegalSourceChunk::query()->whereNotNull('embedding')->where('embedding_model', $model)
            ->whereIn('legal_source_id', $this->publishedIds());
        $vector = (clone $embedded)->exists() ? $this->embeddings->embed(['search_query: '.($english ?? $question)], $audit) : null;

        if ($vector !== null) {
            $mode = 'semantic';
            $minimum = (float) config('legalworkspace.ai.library.min_similarity', 0.7);
            $scores = [];
            (clone $embedded)->select(['id', 'embedding'])->chunkById(500, function ($chunks) use (&$scores, $vector, $minimum, $limit) {
                foreach ($chunks as $chunk) {
                    $score = AiEmbeddings::cosine($vector[0], $chunk->vector() ?? []);
                    if ($score >= $minimum) {
                        $scores[$chunk->id] = $score;
                    }
                }
                if (count($scores) > $limit * 50) {
                    arsort($scores);
                    $scores = array_slice($scores, 0, $limit * 10, true);
                }
            });
        } else {
            $mode = 'keyword';
            $terms = array_values(array_unique([...DocumentIndex::terms($english ?? ''), ...DocumentIndex::terms($question)]));
            $scores = $this->keywordScores($terms);
        }

        arsort($scores);
        $scores = array_slice($scores, 0, $limit * 6, true);
        $chunks = LegalSourceChunk::query()->whereIn('id', array_keys($scores))->with(['source', 'section'])->get()->keyBy('id');

        // First two passages of an entry at most, so the answer does not rest on a single text when
        // several match; if that leaves room (one entry is all that matches), its next best passages fill it.
        $picked = [];
        foreach ([2, PHP_INT_MAX] as $cap) {
            $perSource = [];
            foreach ($scores as $id => $score) {
                $chunk = $chunks[$id] ?? null;
                if ($chunk === null || $chunk->source === null || ! $chunk->source->isPublished()) {
                    continue;
                }
                $perSource[$chunk->legal_source_id] = ($perSource[$chunk->legal_source_id] ?? 0) + 1;
                if ($perSource[$chunk->legal_source_id] > $cap || isset($picked[$id])) {
                    continue;
                }
                $picked[$id] = $score;
                if (count($picked) >= $limit) {
                    break 2;
                }
            }
        }
        arsort($picked);
        $passages = [];
        foreach ($picked as $id => $score) {
            $chunk = $chunks[$id];
            $passages[] = ['source' => $chunk->source, 'section' => $chunk->section, 'content' => $chunk->content, 'score' => round($score, 4)];
        }

        return ['mode' => $passages === [] ? 'none' : $mode, 'passages' => $passages];
    }

    /**
     * @param  list<string>  $terms
     * @return array<int, float> chunk id → score, only passages that contain most of the terms
     */
    private function keywordScores(array $terms): array
    {
        if ($terms === []) {
            return [];
        }
        usort($terms, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        $terms = array_slice($terms, 0, 8);

        $candidates = LegalSourceChunk::query()
            ->whereIn('legal_source_id', $this->publishedIds())
            ->where(function (Builder $q) use ($terms) {
                foreach (array_slice($terms, 0, 4) as $term) {
                    $q->orWhereRaw('LOWER(content) LIKE ?', ['%'.addcslashes($term, '%_\\').'%']);
                }
            })
            ->limit(600)
            ->get(['id', 'content']);

        $scores = [];
        foreach ($candidates as $chunk) {
            $haystack = mb_strtolower($chunk->content);
            $matched = count(array_filter($terms, fn (string $t) => str_contains($haystack, $t)));
            if ($matched >= max(1, (int) ceil(count($terms) * 0.5))) {
                $scores[$chunk->id] = DocumentIndex::keywordScore($terms, $chunk->content);
            }
        }

        return $scores;
    }

    /**
     * Only passages of published entries are searched (Phase 16, D8). Drafts are indexed too, so they are ready the
     * moment they are published, but they never ground an answer.
     *
     * @return Builder<LegalSource>
     */
    private function publishedIds(): Builder
    {
        return LegalSource::query()->published()->select('id');
    }

    /** @return list<array<string, mixed>> chunk rows of the entry's imported text */
    private function passages(LegalSource $source): array
    {
        $max = max(1, (int) config('legalworkspace.ai.library.max_chunks_per_source', 600));
        $now = now();
        $rows = [];
        $add = function (string $content, ?int $sectionId) use (&$rows, $source, $now, $max) {
            if (count($rows) < $max && trim($content) !== '') {
                $rows[] = [
                    'legal_source_id' => $source->id,
                    'legal_source_section_id' => $sectionId,
                    'position' => count($rows),
                    'content' => $content,
                    'created_at' => $now,
                ];
            }
        };

        if ($source->kind === LegalSource::KIND_ACT) {
            foreach ($source->sections()->get() as $section) {
                $head = 'Section '.$section->number.($section->heading ? ' — '.$section->heading : '');
                foreach ($this->splitter->split($section->text) as $piece) {
                    $add($head."\n".$piece, $section->id);
                }
            }
        } else {
            if ($source->summary !== null && trim($source->summary) !== '') {
                foreach ($this->splitter->split($source->summary) as $piece) {
                    $add($piece, null);
                }
            }
            foreach ($this->splitter->split((string) $source->body) as $piece) {
                $add($piece, null);
            }
        }

        return $rows;
    }

    private function embedMissing(LegalSource $source): void
    {
        $model = $this->embeddings->model();
        // Vectors of another embedding model cannot be compared: rebuild them.
        LegalSourceChunk::query()->where('legal_source_id', $source->id)->whereNotNull('embedding')
            ->where('embedding_model', '<>', $model)->update(['embedding' => null, 'embedding_model' => null]);

        $missing = LegalSourceChunk::query()->where('legal_source_id', $source->id)->whereNull('embedding')->orderBy('position')->get(['id', 'content']);
        if ($missing->isNotEmpty() && $this->embeddings->available()) {
            $name = $source->title.($source->citations ? ' ('.$source->citations[0].')' : '');
            foreach ($missing->chunk(max(1, (int) config('legalworkspace.ai.embeddings.batch_size', 32))) as $batch) {
                $vectors = $this->embeddings->embed($batch->map(fn (LegalSourceChunk $c) => 'search_document: '.$name."\n".$c->content)->values()->all());
                if ($vectors === null) {
                    break;
                }
                foreach ($batch->values() as $i => $chunk) {
                    LegalSourceChunk::query()->whereKey($chunk->id)->update([
                        'embedding' => json_encode(array_map(fn ($f) => round($f, 6), $vectors[$i])),
                        'embedding_model' => $model,
                    ]);
                }
            }
        }

        $complete = ! LegalSourceChunk::query()->where('legal_source_id', $source->id)->whereNull('embedding')->exists();
        LegalSource::query()->whereKey($source->id)->update(['indexed_at' => $complete ? now() : null]);
    }
}

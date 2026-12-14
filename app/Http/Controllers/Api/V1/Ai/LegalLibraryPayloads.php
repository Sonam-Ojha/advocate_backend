<?php

namespace App\Http\Controllers\Api\V1\Ai;

use App\Models\LegalImportRun;
use App\Models\LegalSource;
use App\Models\LegalSourceAmendment;
use App\Models\LegalSourceSection;

/** Response shapes of the legal reference library (Phase 10 and the knowledge base extension). */
final class LegalLibraryPayloads
{
    /** @return array<string, mixed> */
    public static function summary(LegalSource $source): array
    {
        return [
            'uuid' => $source->uuid,
            'kind' => $source->kind,
            'title' => $source->title,
            'title_hi' => $source->title_hi,
            'short_name' => $source->short_name,
            'citations' => $source->citations ?? [],
            'court' => $source->court,
            'decided_on' => $source->decided_on?->toDateString(),
            'year' => $source->year,
            'source_url' => $source->source_url,
            'sections_count' => (int) ($source->sections_count ?? $source->sections()->count()),
            'text_status' => $source->text_status,
            'origin' => $source->origin,
            'status' => $source->status,
            'act_number' => $source->act_number,
            'enacted_on' => $source->enacted_on?->toDateString(),
            'commenced_on' => $source->commenced_on?->toDateString(),
            'repealed_on' => $source->repealed_on?->toDateString(),
            'repealed_by' => $source->repealed_by,
            'status_note' => $source->status_note,
            'case_number' => $source->case_number,
            'bench' => $source->bench,
            'license' => $source->license,
            'attribution' => $source->attribution,
            'version' => (int) $source->version,
            'fetched_at' => $source->fetched_at?->toIso8601String(),
            'verified_at' => $source->verified_at?->toIso8601String(),
            'indexed' => $source->indexed_at !== null,
            'updated_at' => $source->updated_at?->toIso8601String(),
            // Phase 16 workflow (advocates only ever receive published entries).
            'publication_status' => $source->publication_status,
            'published_at' => $source->published_at?->toIso8601String(),
            'category' => $source->category,
        ];
    }

    /** Judgment text an advocate's reader gets in one response; the rest is at the official source. */
    public const READER_BODY_CHARACTERS = 20000;

    /**
     * @param  int|null  $bodyLimit  cap on the judgment text (null = all of it)
     * @return array<string, mixed>
     */
    public static function detail(LegalSource $source, ?string $section = null, ?int $bodyLimit = null): array
    {
        $body = $source->body;
        $truncated = $body !== null && $bodyLimit !== null && mb_strlen($body) > $bodyLimit;

        $sections = $source->sections();
        if ($section !== null && $section !== '') {
            $sections->where('number_key', LegalSourceSection::key($section));
        }

        return [
            ...self::summary($source),
            'aliases' => $source->aliases ?? [],
            'summary' => $source->summary,
            'summary_hi' => $source->summary_hi,
            'archived_at' => $source->archived_at?->toIso8601String(),
            'body' => $truncated ? mb_substr((string) $body, 0, $bodyLimit) : $body,
            'body_truncated' => $truncated,
            'sections' => $sections->get()->map(fn (LegalSourceSection $s) => [
                'number' => $s->number,
                'heading' => $s->heading,
                'text' => $s->text,
                'status' => $s->status,
                'effective_from' => $s->effective_from?->toDateString(),
                'note' => $s->note,
            ])->all(),
            'amendments' => $source->amendments()->get()->map(fn (LegalSourceAmendment $a) => [
                'title' => $a->title,
                'act_number' => $a->act_number,
                'year' => $a->year,
                'enacted_on' => $a->enacted_on?->toDateString(),
                'effective_on' => $a->effective_on?->toDateString(),
                'sections' => $a->sections ?? [],
                'note' => $a->note,
                'source_url' => $a->source_url,
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    public static function run(LegalImportRun $run): array
    {
        return [
            'uuid' => $run->uuid,
            'type' => $run->type,
            'params' => $run->params ?? (object) [],
            'status' => $run->status,
            'requested' => $run->requested,
            'created' => $run->created_count,
            'updated' => $run->updated_count,
            'unchanged' => $run->unchanged_count,
            'failed' => $run->failed_count,
            'errors' => $run->errors ?? [],
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}

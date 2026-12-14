<?php

namespace App\Services\Ai\Legal;

use App\Models\LegalSource;
use App\Models\LegalSourceAmendment;
use App\Models\LegalSourceChunk;
use App\Models\LegalSourceSection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Writes acts and judgments into the legal reference library (Super Admin
 * only). Every way of importing — a JSON file, the official act catalogue, the
 * open-data judgment adapters — hands this class the same payload, so the
 * same rules apply to all of them:
 *
 *  - `source_url` is required: every entry points at where it came from.
 *  - An entry is updated in place (same uuid, `version` + 1) when its content
 *    changed, and left alone when it did not; it is found again by
 *    origin + external id, or by kind + name for hand-made imports.
 *  - `text_status` says whether text was really imported. A `link_only` act
 *    (official link, no text) never verifies a citation.
 *  - Nothing is invented here: fields that are not supplied stay empty.
 */
class LegalLibraryImporter
{
    public const MAX_SOURCES = 200;

    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    /** Facts about an act that an import without them does not erase. */
    private const ACT_FACTS = ['short_name', 'aliases', 'act_number', 'enacted_on', 'commenced_on', 'status', 'repealed_on', 'repealed_by', 'status_note'];

    /**
     * @param  array<string, mixed>  $payload  one source, or {sources: [...]}
     * @return array{imported: list<LegalSource>, replaced: int, created: int, updated: int, unchanged: int, results: list<array{source: LegalSource, outcome: string}>}
     */
    public function import(array $payload, ?User $by = null, string $publication = LegalSource::PUBLICATION_PUBLISHED): array
    {
        $sources = self::sourcesOf($payload);
        $this->validator($sources)->validate();

        return DB::transaction(function () use ($sources, $by, $publication) {
            $results = [];
            foreach ($sources as $data) {
                $results[] = $this->store($data, $by, $publication);
            }
            $count = fn (string $outcome) => count(array_filter($results, fn (array $r) => $r['outcome'] === $outcome));

            return [
                'imported' => array_map(fn (array $r) => $r['source'], $results),
                'replaced' => $count(self::UPDATED),
                'created' => $count(self::CREATED),
                'updated' => $count(self::UPDATED),
                'unchanged' => $count(self::UNCHANGED),
                'results' => $results,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $payload  one source, or {sources: [...]}
     * @return mixed the list of sources (validated later)
     */
    public static function sourcesOf(array $payload): mixed
    {
        return array_key_exists('sources', $payload) ? $payload['sources'] : [$payload];
    }

    /**
     * Phase 16 import preview: the validation messages of one source, without writing anything.
     *
     * @return list<string>
     */
    public function errorsFor(mixed $source): array
    {
        $validator = $this->validator([$source]);

        return $validator->fails() ? array_values(array_unique($validator->errors()->all())) : [];
    }

    /**
     * Phase 16 import preview: what importing one valid source would do, with the same matching and checksum as the
     * import itself (created / updated / unchanged) and the entry it would change. Writes nothing.
     *
     * @param  array<string, mixed>  $data  a source for which errorsFor() returned nothing
     * @return array{outcome: string, existing: ?LegalSource, identity: string}
     */
    public function plan(array $data): array
    {
        $prepared = $this->prepare($data);
        $existing = $this->existing($prepared['kind'], $prepared['attributes']['title'], $prepared['origin'], $prepared['external_id']);
        $identity = $this->identity($prepared);
        if ($existing === null) {
            return ['outcome' => self::CREATED, 'existing' => null, 'identity' => $identity];
        }
        if ($prepared['kind'] === LegalSource::KIND_ACT && $existing->hasText() && $prepared['text_status'] === LegalSource::TEXT_LINK_ONLY) {
            $adds = array_filter(self::ACT_FACTS, fn (string $fact) => $existing->getAttribute($fact) === null && ($prepared['attributes'][$fact] ?? null) !== null);

            return ['outcome' => $adds === [] ? self::UNCHANGED : self::UPDATED, 'existing' => $existing, 'identity' => $identity];
        }
        $attributes = $this->withExistingFacts($prepared, $existing);

        return [
            'outcome' => $existing->checksum === $this->checksum($attributes, $prepared) ? self::UNCHANGED : self::UPDATED,
            'existing' => $existing,
            'identity' => $identity,
        ];
    }

    private function validator(mixed $sources): \Illuminate\Validation\Validator
    {
        $validator = Validator::make(['sources' => $sources], $this->rules(), [], $this->attributes());
        $validator->after(function ($validator) use ($sources) {
            foreach (is_array($sources) ? $sources : [] as $i => $source) {
                foreach (is_array($source) ? $this->missing($source) : [] as $field) {
                    $validator->errors()->add("sources.{$i}.{$field}", __('validation.required', ['attribute' => __("ai.library_fields.{$field}")]));
                }
                if (is_array($source) && ($source['text_status'] ?? null) === LegalSource::TEXT_LINK_ONLY && (! empty($source['sections']) || ! empty($source['body']))) {
                    $validator->errors()->add("sources.{$i}.text_status", __('ai.library_link_only_with_text'));
                }
            }
        });

        return $validator;
    }

    /**
     * The normalized attributes of one validated source.
     *
     * @param  array<string, mixed>  $data
     * @return array{kind: string, origin: string, external_id: ?string, sections: list<array<string, mixed>>, amendments: list<array<string, mixed>>, text_status: string, attributes: array<string, mixed>}
     */
    private function prepare(array $data): array
    {
        $kind = $data['kind'];
        $body = self::clean($data['body'] ?? null);
        $textStatus = $data['text_status'] ?? LegalSource::TEXT_IMPORTED;

        $attributes = [
            'kind' => $kind,
            'title' => self::title($data['title']),
            'short_name' => self::clean($data['short_name'] ?? null),
            'aliases' => self::strings($data['aliases'] ?? []),
            'citations' => self::strings($data['citations'] ?? []),
            'court' => self::clean($data['court'] ?? null),
            'decided_on' => $data['decided_on'] ?? null,
            'year' => $data['year'] ?? (isset($data['decided_on']) ? (int) substr((string) $data['decided_on'], 0, 4) : null),
            'source_url' => trim($data['source_url']),
            'summary' => self::clean($data['summary'] ?? null),
            'text_status' => $textStatus,
            'act_number' => self::clean($data['act_number'] ?? null),
            'enacted_on' => $data['enacted_on'] ?? null,
            'commenced_on' => $data['commenced_on'] ?? null,
            'status' => $kind === LegalSource::KIND_ACT ? ($data['status'] ?? null) : null,
            'repealed_on' => $data['repealed_on'] ?? null,
            'repealed_by' => self::clean($data['repealed_by'] ?? null),
            'status_note' => self::clean($data['status_note'] ?? null),
            'case_number' => self::clean($data['case_number'] ?? null),
            'bench' => self::clean($data['bench'] ?? null),
            'body' => $body,
            'license' => self::clean($data['license'] ?? null),
            'attribution' => self::clean($data['attribution'] ?? null),
        ];

        return [
            'kind' => $kind,
            'origin' => $data['origin'] ?? LegalSource::ORIGIN_MANUAL,
            'external_id' => self::clean($data['external_id'] ?? null),
            'sections' => array_values($data['sections'] ?? []),
            'amendments' => array_values($data['amendments'] ?? []),
            'text_status' => $textStatus,
            'attributes' => $attributes,
        ];
    }

    /**
     * Facts the new import does not state stay as they were (e.g. text imported over a catalogue entry).
     *
     * @param  array{kind: string, attributes: array<string, mixed>}  $prepared
     * @return array<string, mixed>
     */
    private function withExistingFacts(array $prepared, ?LegalSource $existing): array
    {
        $attributes = $prepared['attributes'];
        if ($existing !== null && $prepared['kind'] === LegalSource::KIND_ACT) {
            foreach (self::ACT_FACTS as $fact) {
                $current = $existing->getAttribute($fact);
                $attributes[$fact] ??= $current instanceof \DateTimeInterface ? $current->format('Y-m-d') : $current;
            }
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array{sections: list<array<string, mixed>>, amendments: list<array<string, mixed>>}  $prepared
     */
    private function checksum(array $attributes, array $prepared): string
    {
        return hash('sha256', (string) json_encode([$attributes, $prepared['sections'], $prepared['amendments']], JSON_UNESCAPED_UNICODE));
    }

    /**
     * How the import recognises the same entry twice (used by the preview to spot repeats inside one file).
     *
     * @param  array{kind: string, origin: string, external_id: ?string, attributes: array<string, mixed>}  $prepared
     */
    private function identity(array $prepared): string
    {
        $title = $prepared['attributes']['title'];
        $openData = in_array($prepared['origin'], [LegalSource::ORIGIN_SUPREME_COURT, LegalSource::ORIGIN_HIGH_COURT], true);
        if ($openData && $prepared['external_id'] !== null) {
            return $prepared['origin'].':'.$prepared['external_id'];
        }
        if ($prepared['kind'] === LegalSource::KIND_ACT) {
            $year = preg_match('/\b(1[6-9]|20)\d{2}\b/', $title, $m) ? $m[0] : '';

            return 'act:'.ActNames::normalize($title).'|'.$year;
        }

        return 'judgment:'.mb_strtolower($title);
    }

    /**
     * @param  array<string, mixed>  $data  a validated source
     * @param  string  $publication  publication status of an entry created now (Phase 16); an existing entry keeps its own
     * @return array{source: LegalSource, outcome: string}
     */
    private function store(array $data, ?User $by, string $publication = LegalSource::PUBLICATION_PUBLISHED): array
    {
        $prepared = $this->prepare($data);
        ['kind' => $kind, 'origin' => $origin, 'external_id' => $externalId, 'sections' => $sections,
            'amendments' => $amendments, 'text_status' => $textStatus] = $prepared;
        $attributes = $prepared['attributes'];
        $existing = $this->existing($kind, $attributes['title'], $origin, $externalId);
        if ($existing !== null && $kind === LegalSource::KIND_ACT && $existing->hasText() && $textStatus === LegalSource::TEXT_LINK_ONLY) {
            // A link never replaces imported text: only facts the entry lacks are added.
            return $this->fillFacts($existing, $attributes);
        }
        $attributes = $this->withExistingFacts($prepared, $existing);
        $checksum = $this->checksum($attributes, $prepared);
        $tracking = [
            'origin' => $origin,
            'external_id' => $externalId,
            'remote_version' => self::clean($data['remote_version'] ?? null),
            'fetched_at' => $data['fetched_at'] ?? now(),
            // "Verified" is a claim about imported text; a link-only entry has none.
            'verified_at' => $textStatus === LegalSource::TEXT_IMPORTED ? now() : null,
        ];

        if ($existing !== null && $existing->checksum === $checksum) {
            $existing->forceFill(['remote_version' => $tracking['remote_version'] ?? $existing->remote_version, 'fetched_at' => $tracking['fetched_at']])->save();

            return ['source' => $existing, 'outcome' => self::UNCHANGED];
        }

        if ($existing !== null) {
            // Same entry, new content: keep the uuid (stored citations keep pointing at it).
            $existing->sections()->delete();
            $existing->amendments()->delete();
            LegalSourceChunk::query()->where('legal_source_id', $existing->id)->delete();
            $existing->forceFill([...$attributes, ...$tracking, 'checksum' => $checksum, 'version' => $existing->version + 1, 'indexed_at' => null])->save();
            $source = $existing;
        } else {
            $source = LegalSource::query()->create([...$attributes, ...$tracking, 'checksum' => $checksum, 'version' => 1, 'created_by' => $by?->id]);
            $published = $publication === LegalSource::PUBLICATION_PUBLISHED;
            $source->forceFill([
                'publication_status' => $publication,
                'published_at' => $published ? now() : null,
                'published_by' => $published ? $by?->id : null,
            ])->save();
        }

        $rows = [];
        foreach ($sections as $position => $section) {
            $rows[] = [
                'legal_source_id' => $source->id,
                'number' => trim((string) $section['number']),
                'number_key' => LegalSourceSection::key((string) $section['number']),
                'heading' => self::clean($section['heading'] ?? null),
                'text' => trim((string) $section['text']),
                'position' => $position,
                'status' => $section['status'] ?? LegalSourceSection::STATUS_IN_FORCE,
                'effective_from' => $section['effective_from'] ?? null,
                'note' => self::clean($section['note'] ?? null),
            ];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            LegalSourceSection::query()->insert($chunk);
        }
        foreach ($amendments as $position => $amendment) {
            LegalSourceAmendment::query()->create([
                'legal_source_id' => $source->id,
                'title' => self::title($amendment['title']),
                'act_number' => self::clean($amendment['act_number'] ?? null),
                'year' => $amendment['year'] ?? null,
                'enacted_on' => $amendment['enacted_on'] ?? null,
                'effective_on' => $amendment['effective_on'] ?? null,
                'sections' => self::strings($amendment['sections'] ?? []),
                'note' => self::clean($amendment['note'] ?? null),
                'source_url' => self::clean($amendment['source_url'] ?? null),
                'position' => $position,
            ]);
        }

        return ['source' => $source, 'outcome' => $existing !== null ? self::UPDATED : self::CREATED];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{source: LegalSource, outcome: string}
     */
    private function fillFacts(LegalSource $existing, array $attributes): array
    {
        $added = [];
        foreach (self::ACT_FACTS as $fact) {
            if ($existing->getAttribute($fact) === null && ($attributes[$fact] ?? null) !== null) {
                $added[$fact] = $attributes[$fact];
            }
        }
        if ($added === []) {
            return ['source' => $existing, 'outcome' => self::UNCHANGED];
        }
        $existing->forceFill([...$added, 'version' => $existing->version + 1])->save();

        return ['source' => $existing, 'outcome' => self::UPDATED];
    }

    /**
     * The entry this import refers to. Open-data entries are identified by
     * their id at the origin. Acts are identified by name ("The Indian Penal
     * Code, 1860" = "Indian Penal Code, 1860"), so importing an act's text
     * later upgrades its link-only catalogue entry instead of duplicating it.
     */
    private function existing(string $kind, string $title, string $origin, ?string $externalId): ?LegalSource
    {
        $openData = in_array($origin, [LegalSource::ORIGIN_SUPREME_COURT, LegalSource::ORIGIN_HIGH_COURT], true);
        if ($openData && $externalId !== null) {
            return LegalSource::query()->where('origin', $origin)->where('external_id', $externalId)->first();
        }
        if ($kind === LegalSource::KIND_ACT) {
            $name = ActNames::normalize($title);
            $year = preg_match('/\b(1[6-9]|20)\d{2}\b/', $title, $m) ? $m[0] : null;

            return LegalSource::query()->where('kind', $kind)->orderBy('id')->get()->first(
                fn (LegalSource $act) => ActNames::normalize($act->title) === $name
                    && (preg_match('/\b(1[6-9]|20)\d{2}\b/', $act->title, $y) ? $y[0] : null) === $year
            );
        }

        return LegalSource::query()->where('kind', $kind)->where('title', $title)
            ->whereIn('origin', [LegalSource::ORIGIN_MANUAL, LegalSource::ORIGIN_CATALOGUE])->first();
    }

    /**
     * What an entry of its kind cannot do without: an act needs its sections
     * unless it is only a link to the official text; a judgment is known by a
     * reporter / neutral citation or, failing that, its case number.
     *
     * @param  array<string, mixed>  $source
     * @return list<string>
     */
    private function missing(array $source): array
    {
        $kind = $source['kind'] ?? null;
        $linkOnly = ($source['text_status'] ?? null) === LegalSource::TEXT_LINK_ONLY;
        if ($kind === LegalSource::KIND_ACT && ! $linkOnly && empty($source['sections'])) {
            return ['sections'];
        }
        if ($kind === LegalSource::KIND_JUDGMENT && empty($source['citations']) && trim((string) ($source['case_number'] ?? '')) === '') {
            return ['citations'];
        }
        if ($kind === LegalSource::KIND_JUDGMENT && $linkOnly) {
            return ['body'];
        }

        return [];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        $date = ['nullable', 'date_format:Y-m-d'];

        return [
            'sources' => ['required', 'array', 'min:1', 'max:'.self::MAX_SOURCES],
            'sources.*' => ['required', 'array'],
            'sources.*.kind' => ['required', Rule::in(LegalSource::KINDS)],
            'sources.*.title' => ['required', 'string', 'max:250', 'regex:/\S/u'],
            'sources.*.short_name' => ['nullable', 'string', 'max:40'],
            'sources.*.aliases' => ['nullable', 'array', 'max:20'],
            'sources.*.aliases.*' => ['string', 'max:120'],
            'sources.*.year' => ['nullable', 'integer', 'between:1600,2100'],
            'sources.*.source_url' => ['required', 'string', 'max:500', 'url:http,https'],
            'sources.*.court' => ['nullable', 'string', 'max:200'],
            'sources.*.decided_on' => $date,
            'sources.*.summary' => ['nullable', 'string', 'max:20000'],
            'sources.*.text_status' => ['nullable', Rule::in(LegalSource::TEXT_STATUSES)],
            'sources.*.origin' => ['nullable', Rule::in(LegalSource::ORIGINS)],
            'sources.*.external_id' => ['nullable', 'string', 'max:190'],
            'sources.*.remote_version' => ['nullable', 'string', 'max:120'],
            'sources.*.fetched_at' => ['nullable', 'date'],
            'sources.*.act_number' => ['nullable', 'string', 'max:20'],
            'sources.*.enacted_on' => $date,
            'sources.*.commenced_on' => $date,
            'sources.*.status' => ['nullable', Rule::in(LegalSource::STATUSES)],
            'sources.*.repealed_on' => $date,
            'sources.*.repealed_by' => ['nullable', 'string', 'max:250'],
            'sources.*.status_note' => ['nullable', 'string', 'max:500'],
            'sources.*.case_number' => ['nullable', 'string', 'max:200'],
            'sources.*.bench' => ['nullable', 'string', 'max:500'],
            'sources.*.body' => ['nullable', 'string', 'max:3000000'],
            'sources.*.license' => ['nullable', 'string', 'max:60'],
            'sources.*.attribution' => ['nullable', 'string', 'max:300'],
            'sources.*.citations' => ['nullable', 'array', 'max:10'],
            'sources.*.citations.*' => ['string', 'max:120'],
            'sources.*.sections' => ['nullable', 'array', 'max:3000'],
            'sources.*.sections.*.number' => ['required', 'string', 'max:20', 'regex:/\S/u'],
            'sources.*.sections.*.heading' => ['nullable', 'string', 'max:300'],
            'sources.*.sections.*.text' => ['required', 'string', 'max:20000', 'regex:/\S/u'],
            'sources.*.sections.*.status' => ['nullable', Rule::in(LegalSourceSection::STATUSES)],
            'sources.*.sections.*.effective_from' => $date,
            'sources.*.sections.*.note' => ['nullable', 'string', 'max:500'],
            'sources.*.amendments' => ['nullable', 'array', 'max:500'],
            'sources.*.amendments.*.title' => ['required', 'string', 'max:250', 'regex:/\S/u'],
            'sources.*.amendments.*.act_number' => ['nullable', 'string', 'max:20'],
            'sources.*.amendments.*.year' => ['nullable', 'integer', 'between:1600,2100'],
            'sources.*.amendments.*.enacted_on' => $date,
            'sources.*.amendments.*.effective_on' => $date,
            'sources.*.amendments.*.sections' => ['nullable', 'array', 'max:500'],
            'sources.*.amendments.*.sections.*' => ['string', 'max:20'],
            'sources.*.amendments.*.note' => ['nullable', 'string', 'max:2000'],
            'sources.*.amendments.*.source_url' => ['nullable', 'string', 'max:500', 'url:http,https'],
        ];
    }

    /** @return array<string, string> readable names, so messages do not show "sources.0.source_url" */
    private function attributes(): array
    {
        $names = [];
        foreach (['kind', 'title', 'short_name', 'aliases', 'year', 'source_url', 'court', 'decided_on', 'summary', 'text_status', 'origin',
            'external_id', 'act_number', 'enacted_on', 'commenced_on', 'status', 'repealed_on', 'repealed_by', 'status_note', 'case_number',
            'bench', 'body', 'license', 'attribution', 'citations', 'sections', 'amendments'] as $field) {
            $names["sources.*.{$field}"] = __("ai.library_fields.{$field}");
        }
        foreach (['number', 'heading', 'text', 'status', 'effective_from', 'note'] as $field) {
            $names["sources.*.sections.*.{$field}"] = __("ai.library_fields.section_{$field}");
        }
        foreach (['title', 'act_number', 'year', 'enacted_on', 'effective_on', 'sections', 'note', 'source_url'] as $field) {
            $names["sources.*.amendments.*.{$field}"] = __("ai.library_fields.amendment_{$field}");
        }

        return $names;
    }

    private static function title(string $title): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $title));
    }

    /** @return list<string>|null */
    private static function strings(mixed $values): ?array
    {
        $values = array_values(array_filter(array_map(fn ($v) => trim((string) $v), is_array($values) ? $values : [])));

        return $values !== [] ? $values : null;
    }

    private static function clean(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : null;

        return $value !== '' ? $value : null;
    }
}

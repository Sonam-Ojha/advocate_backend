<?php

namespace App\Services\Ai\Legal;

use App\Models\LegalSource;
use App\Models\LegalSourceSection;

/**
 * Checks the legal references of an AI answer (Phase 10, owner decision):
 * a reference is "verified" only when it matches the legal reference library
 * (an imported act that has that section, or an imported judgment) or appears
 * in one of the case documents the user may open. Everything else is
 * "not_verified" and the apps say so.
 *
 * Independently of that, a statute reference to an act the library knows
 * gets a `law` note: where the act is officially published, whether its text
 * is in the library, and whether it has been repealed (and by what). An act
 * known only as an official link is never "verified".
 */
class CitationVerifier
{
    public function __construct(
        private readonly CitationExtractor $extractor,
        private readonly LegalLibrary $library,
    ) {}

    /**
     * @param  callable(): list<array{uuid: string, title: string, text: string}>  $documents  loaded only when needed
     * @return array{citations: list<array<string, mixed>>, verification: array{verified: int, not_verified: int}}
     */
    public function verify(string $answer, callable $documents): array
    {
        $references = $this->extractor->extract($answer);
        $citations = [];
        $texts = null;

        foreach ($references as $reference) {
            $source = $this->inLibrary($reference);
            if ($source === null) {
                $texts ??= array_map(fn (array $d) => [...$d, 'key' => LegalLibrary::partyKey($d['text']), 'compact' => LegalLibrary::citationKey($d['text'])], $documents());
                $source = $this->inDocuments($reference, $texts);
            }

            $citations[] = array_filter([
                'text' => $reference['text'],
                'kind' => $reference['kind'],
                'status' => $source !== null ? 'verified' : 'not_verified',
                'act' => $reference['act'],
                'section' => $reference['section'],
                'source' => $source,
                'law' => $reference['kind'] === 'statute' ? $this->law($reference['act']) : null,
            ], fn ($value) => $value !== null);
        }

        // "Sections 302, 307 and 379" that the library cannot confirm is one reference to check, not three identical rows.
        $seen = [];
        $citations = array_values(array_filter($citations, function (array $citation) use (&$seen) {
            if ($citation['status'] === 'verified') {
                return true;
            }
            $key = $citation['kind'].'|'.mb_strtolower($citation['text']);

            return ! isset($seen[$key]) && ($seen[$key] = true);
        }));

        $verified = count(array_filter($citations, fn ($c) => $c['status'] === 'verified'));

        return [
            'citations' => $citations,
            'verification' => ['verified' => $verified, 'not_verified' => count($citations) - $verified],
        ];
    }

    /** @param  array<string, mixed>  $reference */
    private function inLibrary(array $reference): ?array
    {
        if ($reference['kind'] === 'statute') {
            $act = $reference['act'] !== null ? $this->library->findAct($reference['act']) : null;
            $section = $act !== null && $reference['section'] !== null ? $this->library->findSection($act, $reference['section']) : null;

            return $section !== null ? array_filter([
                'type' => 'library',
                'uuid' => $act->uuid,
                'title' => $act->title,
                'section' => $section->number,
                'heading' => $section->heading,
                'section_status' => $section->status !== LegalSourceSection::STATUS_IN_FORCE ? $section->status : null,
                'url' => $act->source_url,
            ], fn ($value) => $value !== null) : null;
        }

        $judgment = $this->library->findJudgment($reference['citation'], $reference['parties']);

        return $judgment !== null ? array_filter([
            'type' => 'library',
            'uuid' => $judgment->uuid,
            'title' => $judgment->title,
            'citation' => ($judgment->citations ?? [])[0] ?? null,
            'url' => $judgment->source_url,
        ], fn ($value) => $value !== null) : null;
    }

    /** @return array<string, mixed>|null what the library knows about the act itself */
    private function law(?string $name): ?array
    {
        $act = $name !== null ? $this->library->findAct($name) : null;

        return $act !== null ? self::lawNote($act) : null;
    }

    /** @return array<string, mixed> */
    public static function lawNote(LegalSource $act): array
    {
        return array_filter([
            'uuid' => $act->uuid,
            'title' => $act->title,
            'url' => $act->source_url,
            'text_status' => $act->text_status,
            'status' => $act->status,
            'commenced_on' => $act->commenced_on?->toDateString(),
            'repealed_on' => $act->repealed_on?->toDateString(),
            'repealed_by' => $act->repealed_by,
        ], fn ($value) => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $reference
     * @param  list<array{uuid: string, title: string, text: string, key: string, compact: string}>  $documents
     */
    private function inDocuments(array $reference, array $documents): ?array
    {
        if ($documents === []) {
            return null;
        }

        $needles = match (true) {
            $reference['citation'] !== null => [['compact', LegalLibrary::citationKey($reference['citation'])]],
            $reference['parties'] !== null => [['key', LegalLibrary::partyKey($reference['parties'][0].' v '.$reference['parties'][1])]],
            default => $this->statuteNeedles($reference),
        };

        foreach ($documents as $document) {
            foreach ($needles as [$field, $needle]) {
                if ($needle !== '' && mb_strlen($needle) >= 3 && str_contains($document[$field], $needle)) {
                    return ['type' => 'document', 'uuid' => $document['uuid'], 'title' => $document['title']];
                }
            }
        }

        return null;
    }

    /**
     * "Section 420 IPC" counts as found in a document that mentions section 420
     * of the same act (by its name or short form) close together.
     *
     * @param  array<string, mixed>  $reference
     * @return list<array{0: string, 1: string}>
     */
    private function statuteNeedles(array $reference): array
    {
        if ($reference['act'] === null || $reference['section'] === null) {
            return [];
        }
        $section = mb_strtolower(LegalSourceSection::key($reference['section']));
        $names = array_unique([ActNames::normalize($reference['act']), mb_strtolower(trim((string) $reference['act']))]);
        $needles = [];
        foreach ($names as $name) {
            $name = LegalLibrary::partyKey($name);
            foreach (['section', 'sec', 's', 'u s', 'धारा', 'article', 'अनुच्छेद'] as $word) {
                $needles[] = ['key', "{$word} {$section} {$name}"];
                $needles[] = ['key', "{$word} {$section} of {$name}"];
                $needles[] = ['key', "{$word} {$section} of the {$name}"];
            }
            $needles[] = ['key', "{$name} की धारा {$section}"];
        }

        return $needles;
    }
}

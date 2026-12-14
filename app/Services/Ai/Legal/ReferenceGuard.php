<?php

namespace App\Services\Ai\Legal;

/**
 * No reference from a model's memory (docs/LEGAL_KNOWLEDGE_BASE.md "Never fabricated").
 *
 * A section or a judgment may stay in an answer only when it was verified
 * (the library or the case's documents), or it stands in the material given
 * for the question, or the user wrote it. A sentence that cites anything else
 * is removed by the server (with the rest of its line) — a model that invents
 * "A v. B (2019) 12 SCC 769" cannot be told apart from one that remembers it,
 * so neither is shown. When that takes most of the answer away, the whole
 * answer is replaced by a plain statement of what happened.
 */
final class ReferenceGuard
{
    /** "v." in any script the models use for it. */
    private const VERSUS = '(?:v\.|vs\.?|versus|बनाम|वी\.|विरुद्ध)';

    /** Things that look like a law report citation, whatever the reporter is called. */
    private const REPORTS = [
        '\(\d{4}\)\s*\d{1,3}\s*[^\s\d()]{1,15}\s*\d{1,5}',
        '\b\d{4}\s*\(\d{1,3}\)\s*[^\s\d()]{2,10}\s*\d{1,5}',
        '\bAIR\s*\d{4}\s*\S{1,10}\s*\d{1,5}',
        '\b\d{4}\s*(?:INSC|SCC\s*OnLine)\s*\S*\s*\d{1,6}',
        '\[\d{4}\]\s*\d{1,3}\s*[^\s\d\[\]]{2,10}\s*\d{1,5}',
    ];

    private const SECTION_WORDS = ['section', 'sections', 'sec', 's', 'u s', 'धारा', 'article', 'articles', 'art', 'अनुच्छेद', 'dhara', 'dhaara', 'anuchhed', 'anuched'];

    private const SMALL_WORDS = ['the', 'of', 'and', 'for', 'anr', 'ors', 'others', 'another', 'state', 'union', 'india', 'v', 'mr', 'mrs', 'dr', 'shri', 'smt', 'ltd', 'pvt', 'co'];

    public function __construct(
        private readonly CitationExtractor $extractor,
        private readonly LegalLibrary $library,
    ) {}

    /** `all` (sections and judgments), `judgments` (sections stay, marked "not verified") or `off`. */
    public static function mode(): string
    {
        $mode = (string) config('legalworkspace.ai.library.strict_references', 'all');

        return in_array($mode, ['all', 'judgments', 'off'], true) ? $mode : 'all';
    }

    /**
     * What a reference may be supported by.
     *
     * @param  string  $known  the material given for the question, the question and the earlier turns
     * @param  list<array<string, mixed>>  $citations  the answer's checked citations (CitationVerifier)
     * @return array{party: string, compact: string, verified: list<string>}
     */
    public function index(string $known, array $citations = []): array
    {
        $verified = [];
        foreach ($citations as $citation) {
            if (($citation['status'] ?? null) === 'verified') {
                $verified[] = (string) $citation['text'];
                $known .= "\n".$citation['text']."\n".($citation['source']['title'] ?? '')."\n".($citation['source']['citation'] ?? '');
            }
        }

        return [
            'party' => ' '.LegalLibrary::partyKey($known).' ',
            'compact' => LegalLibrary::citationKey($known),
            'verified' => array_map(fn (string $text) => mb_strtolower((string) preg_replace('/\s+/u', ' ', $text)), $verified),
        ];
    }

    /**
     * Whether a sentence of an answer may be shown (used sentence by sentence while an answer streams).
     *
     * @param  array{party: string, compact: string, verified: list<string>}  $index
     */
    public function allows(string $line, array $index): bool
    {
        return self::mode() === 'off' || trim($line) === '' || ! $this->citesFromMemory($line, $index);
    }

    /**
     * Sentences of a text, each with the white space that follows it (joined, they give the text back).
     * A full stop ends a sentence only after a word of four letters or more and before a capital,
     * a list mark or another script, so "A & Ors. v. B" and "Corp. v. C" stay in one piece.
     *
     * @return list<string>
     */
    public static function sentences(string $text): array
    {
        $parts = preg_split('/(\n+|(?:(?<=[\p{L}\p{M}\p{N})\]"”’*]{4}[.!?])|(?<=\d\d[.!?])|(?<=।))[ \t]+(?=[\p{Lu}\p{Lo}*•"“\-]|\d{1,2}[.)]\s))/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        $sentences = [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 && $sentences !== []) {
                $sentences[count($sentences) - 1] .= $part;
            } elseif ($part !== '') {
                $sentences[] = $part;
            }
        }

        return $sentences;
    }

    /**
     * The answer without what cites from memory: such a sentence goes, with the rest of its line
     * (what follows a reference on a line describes it).
     *
     * @param  string  $known  the material given for the question, the question and the earlier turns
     * @param  list<array<string, mixed>>  $citations  the answer's checked citations (CitationVerifier)
     * @return array{text: string, removed: int, withheld: bool}
     */
    public function filter(string $answer, string $known, array $citations, string $language): array
    {
        if (self::mode() === 'off' || trim($answer) === '') {
            return ['text' => $answer, 'removed' => 0, 'withheld' => false];
        }
        $index = $this->index($known, $citations);

        $kept = [];
        $removed = 0;
        $dropped = 0;
        foreach (preg_split('/\R/u', $answer) ?: [] as $line) {
            $keep = '';
            foreach (self::sentences($line) as $sentence) {
                if ($this->citesFromMemory($sentence, $index)) {
                    $removed++;
                    $dropped += mb_strlen($line) - mb_strlen($keep);
                    break;
                }
                $keep .= $sentence;
            }
            // A list mark or a heading left alone says nothing.
            if ($keep !== $line && mb_strlen(trim($keep, " \t*-•#:.0123456789)")) < 12) {
                continue;
            }
            $kept[] = rtrim($keep);
        }
        if ($removed === 0) {
            return ['text' => $answer, 'removed' => 0, 'withheld' => false];
        }

        $text = trim((string) preg_replace('/\n{3,}/u', "\n\n", implode("\n", $kept)));
        if (mb_strlen($text) < 20 || mb_strlen($text) * 2 < $dropped) {
            return ['text' => __('ai.reference_guard.withheld', ['count' => $removed], $language), 'removed' => $removed, 'withheld' => true];
        }

        return ['text' => $text."\n\n".__('ai.reference_guard.removed', ['count' => $removed], $language), 'removed' => $removed, 'withheld' => false];
    }

    /** @param  array{party: string, compact: string, verified: list<string>}  $index */
    private function citesFromMemory(string $line, array $index): bool
    {
        foreach ($this->extractor->extract($line) as $reference) {
            if (in_array(mb_strtolower((string) preg_replace('/\s+/u', ' ', $reference['text'])), $index['verified'], true)) {
                continue;
            }
            $supported = match (true) {
                $reference['kind'] === 'statute' => self::mode() !== 'all' || $this->statuteKnown($reference, $index['party']),
                $reference['citation'] !== null => str_contains($index['compact'], LegalLibrary::citationKey($reference['citation'])),
                default => $this->partiesKnown((array) $reference['parties'], $index['party']),
            };
            if (! $supported) {
                return true;
            }
        }

        // What the extractor does not read: names in other scripts ("क बनाम ख") and reporters it does not know.
        foreach (self::REPORTS as $pattern) {
            if (preg_match_all("/{$pattern}/u", $line, $m)) {
                foreach ($m[0] as $citation) {
                    if (! str_contains($index['compact'], LegalLibrary::citationKey($citation))) {
                        return true;
                    }
                }
            }
        }
        if (preg_match_all('/([\p{L}\p{M}\p{N}.\'’&]+)\s+'.self::VERSUS.'\s+([\p{L}\p{M}\p{N}.\'’&]+)/u', $line, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $pair = LegalLibrary::partyKey($match[1]).' v '.LegalLibrary::partyKey($match[2]);
                if (! str_contains($index['party'], ' '.$pair.' ')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * "Section 302 of the Indian Penal Code" is known when the material or the
     * question mentions section 302 and that act under any of its names.
     *
     * @param  array<string, mixed>  $reference
     */
    private function statuteKnown(array $reference, string $known): bool
    {
        $number = LegalLibrary::partyKey((string) $reference['section']);
        $base = LegalLibrary::partyKey((string) preg_replace('/\(.*$/u', '', (string) $reference['section']));
        $numbered = false;
        foreach (self::SECTION_WORDS as $word) {
            foreach (array_unique([$number, $base]) as $n) {
                if ($n !== '' && preg_match('/ '.preg_quote($word, '/').' (?:[\p{L}\p{N}]+ (?:and |, )?){0,6}?'.preg_quote($n, '/').'(?: |$)/u', $known)) {
                    $numbered = true;
                    break 2;
                }
            }
        }
        if (! $numbered) {
            return false;
        }
        if ($reference['act'] === null) {
            return true;
        }
        foreach ($this->actNames((string) $reference['act']) as $name) {
            if (mb_strlen($name) >= 2 && str_contains($known, ' '.$name.' ')) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> every name the act goes by, as it would read in normalized text */
    private function actNames(string $act): array
    {
        $normal = ActNames::normalize($act);
        $names = [LegalLibrary::partyKey($act), LegalLibrary::partyKey($normal)];
        foreach (ActNames::ABBREVIATIONS as $short => $full) {
            if ($full === $normal) {
                $names[] = LegalLibrary::partyKey($short);
            }
        }
        $source = $this->library->findAct($act);
        if ($source !== null) {
            foreach (ActNames::namesOf($source->title, $source->short_name, $source->aliases) as $name) {
                $names[] = LegalLibrary::partyKey($name);
            }
        }

        return array_values(array_unique(array_filter($names)));
    }

    /**
     * Party names are known when every distinctive word of both sides stands in
     * the material ("Vijay Singh v. State of Bihar" for "Vijay Singh @ Vijay Kr.
     * Sharma v. The State of Bihar").
     *
     * @param  array<int, string>  $parties
     */
    private function partiesKnown(array $parties, string $known): bool
    {
        $words = array_filter(
            explode(' ', LegalLibrary::partyKey(implode(' ', $parties))),
            fn (string $word) => mb_strlen($word) >= 3 && ! in_array($word, self::SMALL_WORDS, true),
        );
        if ($words === []) {
            return str_contains($known, ' '.LegalLibrary::partyKey(($parties[0] ?? '').' v '.($parties[1] ?? '')).' ');
        }
        foreach ($words as $word) {
            if (! str_contains($known, ' '.$word.' ')) {
                return false;
            }
        }

        return true;
    }
}

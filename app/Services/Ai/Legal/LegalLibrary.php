<?php

namespace App\Services\Ai\Legal;

use App\Models\LegalSource;
use App\Models\LegalSourceSection;
use Illuminate\Support\Collection;

/**
 * Lookups in the legal reference library (Phase 10). The library holds only
 * what a Super Admin imported from official sources; when something is not
 * there, the answer is "not found", never a guess. Only published entries
 * count (Phase 16): a draft or archived entry is "not in the library".
 */
class LegalLibrary
{
    /**
     * The lists are memoised on the request object, not on this instance: controllers (and the services injected into
     * them) are reused between requests, and an entry published or archived (Phase 16) must count from the next request.
     */
    private const MEMO = 'legal_library_memo';

    /**
     * Entries whose text was really imported (what citations can be verified
     * against). Link-only catalogue entries are not counted.
     *
     * @return array{acts: int, judgments: int}
     */
    public function counts(): array
    {
        $byKind = LegalSource::query()->published()->where('text_status', LegalSource::TEXT_IMPORTED)
            ->whereIn('kind', [LegalSource::KIND_ACT, LegalSource::KIND_JUDGMENT])
            ->selectRaw('kind, COUNT(*) AS aggregate')->groupBy('kind')->pluck('aggregate', 'kind');

        return ['acts' => (int) ($byKind[LegalSource::KIND_ACT] ?? 0), 'judgments' => (int) ($byKind[LegalSource::KIND_JUDGMENT] ?? 0)];
    }

    /**
     * The library act a name refers to ("BNS", "Bharatiya Nyaya Sanhita, 2023",
     * an alias). It may be a link-only entry (no text): such an act tells where
     * the law is published and whether it is repealed, but has no sections.
     */
    public function findAct(?string $name): ?LegalSource
    {
        $wanted = ActNames::normalize($name);
        if ($wanted === '') {
            return null;
        }
        $raw = mb_strtolower(trim((string) $name));

        return $this->acts()->first(function (LegalSource $act) use ($wanted, $raw) {
            $names = ActNames::namesOf($act->title, $act->short_name, $act->aliases);

            return in_array($wanted, $names, true) || in_array($raw, $names, true);
        });
    }

    public function findSection(LegalSource $act, string $number): ?LegalSourceSection
    {
        if (! $act->hasText()) {
            return null;
        }
        $key = LegalSourceSection::key($number);

        return $act->sections()->where('number_key', $key)->orderBy('position')->first();
    }

    /** A library judgment with this reporter citation or these party names. */
    public function findJudgment(?string $citation, ?array $parties): ?LegalSource
    {
        $citationKey = $citation !== null ? self::citationKey($citation) : null;
        $partyKey = $parties !== null ? self::partyKey($parties[0].' v '.$parties[1]) : null;

        if ($citationKey !== null) {
            $byCitation = $this->judgments()->first(function (LegalSource $judgment) use ($citationKey) {
                foreach ([...($judgment->citations ?? []), ...array_filter([$judgment->case_number])] as $known) {
                    if (self::citationKey((string) $known) === $citationKey) {
                        return true;
                    }
                }

                return false;
            });
            if ($byCitation !== null || $partyKey === null) {
                return $byCitation;
            }
        }
        if ($partyKey === null || $partyKey === '') {
            return null;
        }

        // Party names: the same title, or a shorter form of it made of whole words that
        // covers at least half of the title ("Sharma v. State of Bihar" for "Vijay Singh @
        // Vijay Kr. Sharma v. The State of Bihar"). Two entries that fit = not verified.
        $exact = $this->judgments()->first(fn (LegalSource $judgment) => self::partyKey($judgment->title) === $partyKey);
        if ($exact !== null) {
            return $exact;
        }
        $words = count(explode(' ', $partyKey));
        $matches = $this->judgments()->filter(function (LegalSource $judgment) use ($partyKey, $words) {
            $title = self::partyKey($judgment->title);
            if ($title === '') {
                return false;
            }
            $titleWords = count(explode(' ', $title));
            if (str_contains(" {$title} ", " {$partyKey} ")) {
                return $words * 2 >= $titleWords;
            }

            return str_contains(" {$partyKey} ", " {$title} ") && $titleWords * 2 >= $words;
        });

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Sections the question names ("Section 103 BNS", "धारा 103 भारतीय न्याय
     * संहिता") that are in the library: public law text the assistant may read.
     *
     * @return list<array{act: LegalSource, section: LegalSourceSection}>
     */
    public function sectionsMentionedIn(string $text, int $limit = 4): array
    {
        $found = [];
        foreach ((new CitationExtractor)->extract($text) as $reference) {
            if ($reference['kind'] !== 'statute' || $reference['act'] === null || $reference['section'] === null) {
                continue;
            }
            $act = $this->findAct($reference['act']);
            $section = $act !== null ? $this->findSection($act, $reference['section']) : null;
            if ($section !== null) {
                $found[$section->id] = ['act' => $act, 'section' => $section];
            }
            if (count($found) >= $limit) {
                break;
            }
        }

        return array_values($found);
    }

    /**
     * Library acts the text names ("IPC", "the Hindu Marriage Act", "भारतीय दंड
     * संहिता"), with or without a section number.
     *
     * @return list<LegalSource>
     */
    public function actsMentionedIn(string $text, int $limit = 5): array
    {
        $haystack = ' '.self::partyKey($text).' ';
        $found = [];
        foreach ($this->acts() as $act) {
            foreach (ActNames::namesOf($act->title, $act->short_name, $act->aliases) as $name) {
                $needle = self::partyKey($name);
                if (mb_strlen($needle) >= 3 && str_contains($haystack, ' '.$needle.' ')) {
                    $found[ActNames::normalize($act->title)] ??= $act;
                    break;
                }
            }
            if (count($found) >= $limit) {
                break;
            }
        }

        return array_values($found);
    }

    /** "(2017) 10 SCC 1" and "(2017)10 SCC 1" → "201710scc1". */
    public static function citationKey(string $citation): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($citation));
    }

    /** "State of X vs. Y" → "state of x v y" (punctuation and v. / vs / versus unified). */
    public static function partyKey(string $text): string
    {
        $text = mb_strtolower($text);
        $text = (string) preg_replace('/\b(vs\.?|versus|v\.)(?=\s)/u', ' v ', $text);
        $text = str_replace('बनाम', ' v ', $text);
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** @return Collection<int, LegalSource> */
    private function acts(): Collection
    {
        // Acts with imported text first: a name shared with a link-only entry resolves to the text.
        // Only published entries (Phase 16, D8): drafts and archived entries never verify, ground or answer anything.
        return $this->memo('acts', fn () => LegalSource::query()->published()->where('kind', LegalSource::KIND_ACT)
            ->get(['id', 'uuid', 'kind', 'title', 'short_name', 'aliases', 'source_url', 'text_status', 'status', 'commenced_on', 'repealed_on', 'repealed_by', 'status_note'])
            ->sortBy(fn (LegalSource $act) => [$act->hasText() ? 0 : 1, $act->id])
            ->values());
    }

    /** @return Collection<int, LegalSource> */
    private function judgments(): Collection
    {
        return $this->memo('judgments', fn () => LegalSource::query()->published()->where('kind', LegalSource::KIND_JUDGMENT)->where('text_status', LegalSource::TEXT_IMPORTED)
            ->get(['id', 'uuid', 'kind', 'title', 'citations', 'case_number', 'court', 'decided_on', 'source_url', 'text_status']));
    }

    /**
     * @param  callable(): Collection<int, LegalSource>  $load
     * @return Collection<int, LegalSource>
     */
    private function memo(string $key, callable $load): Collection
    {
        $attributes = request()->attributes;
        $memo = $attributes->get(self::MEMO, []);
        if (! isset($memo[$key])) {
            $memo[$key] = $load();
            $attributes->set(self::MEMO, $memo);
        }

        return $memo[$key];
    }
}

<?php

namespace App\Services\Ai\Legal;

/**
 * Finds legal references in an AI answer (Phase 10): statute sections
 * ("Section 103 of the BNS", "S. 438 CrPC", "Article 21", "धारा 103 भारतीय न्याय
 * संहिता", "अनुच्छेद 21") and judgments (reporter citations such as
 * "(2017) 10 SCC 1", "AIR 1973 SC 1461", "2023 INSC 123", and party names
 * "A v. B"). It only finds them; CitationVerifier decides what is verified.
 */
final class CitationExtractor
{
    private const NUMBER = '\d{1,4}(?:[A-Z]{1,2}|[a-z](?![a-z]))?(?:\s*\(\s*[0-9a-zA-Z]{1,4}\s*\))*';

    /** Short forms, in any letter case ("ipc", "CrPC"): questions are typed without capitals. */
    private const ABBREVIATION = '(?i:BNSS|BNS|BSA|IPC|Cr\.?\s?P\.?C\.?|C\.?P\.?C\.?|IEA|NI\s+Act)(?![A-Za-z])';

    private const ACT_NAME = '(?:[A-Z][A-Za-z]+\s+)(?:(?:of|and|the|[A-Z][A-Za-z]+)\s+){0,6}(?:Act|Sanhita|Code|Adhiniyam|Procedure)(?:,?\s*(?:18|19|20)\d{2})?';

    private const HINDI_ACT = 'भारतीय न्याय संहिता|भारतीय नागरिक सुरक्षा संहिता|भारतीय साक्ष्य अधिनियम|भारतीय दंड संहिता|दंड प्रक्रिया संहिता|सिविल प्रक्रिया संहिता|[\p{Devanagari}]+(?:\s+[\p{Devanagari}]+){0,4}\s+(?:अधिनियम|संहिता)';

    private const REPORTERS = [
        '\(\d{4}\)\s*\d{1,3}\s*SCC\s*\d{1,4}',
        '\d{4}\s*SCC\s*OnLine\s*[A-Z][A-Za-z]{1,10}\s*\d{1,6}',
        'AIR\s*\d{4}\s*[A-Z][A-Za-z]{1,10}\s*\d{1,5}',
        '\d{4}\s*INSC\s*\d{1,5}',
        '\[\d{4}\]\s*\d{1,3}\s*S\.?C\.?R\.?\s*\d{1,5}',
    ];

    /** One word of a party name: initials ("K.S."), a common abbreviation ("Ors."), or a capitalised word. */
    private const PARTY_WORD = "(?:(?:[A-Z]\.){1,3}|(?:Pvt|Ltd|Co|Ors|Anr|Smt|Shri|Dr|Mr|Mrs|Ms|Corpn|Corp|Bros|Govt|Kr|Km|Mohd|Md|Sk|Rep|Retd|Thr|Dy|Addl|Asst|Supdt|Dist|Distt|Deptt|Dept|Secy|Assn|Jr|Sr|St|Col|Maj|Capt|Lt|Prof)\.|[A-Z][A-Za-z&'’]*)";

    private const PARTY = self::PARTY_WORD.'(?:\s+(?:'.self::PARTY_WORD.'|of|and|for|&|@)){0,12}';

    private const TRAILING_WORDS = ['of', 'and', 'for', '&', '@'];

    private const LEADING_WORDS = ['in', 'see', 'as', 'also', 'cf', 'the', 'and', 'per', 'following', 'under', 'refer', 'read', 'case', 'judgment', 'held'];

    /**
     * @return list<array{text: string, kind: string, act: ?string, section: ?string, citation: ?string, parties: ?array{0: string, 1: string}}>
     */
    public function extract(string $text): array
    {
        $found = [];
        $add = function (array $item) use (&$found) {
            $key = $item['kind'].'|'.($item['section'] ?? '').'|'.mb_strtolower((string) preg_replace('/\s+/u', ' ', $item['text']));
            $found[$key] ??= $item;
        };
        $n = self::NUMBER;
        $abbr = self::ABBREVIATION;
        $act = self::ACT_NAME;
        $hindiAct = self::HINDI_ACT;

        // Section 103 of the Bharatiya Nyaya Sanhita, 2023 · S. 438 CrPC · u/s 138 NI Act · Section 9 (no act)
        preg_match_all("/\b(?:(?i:sections?|sec\.|u\/s\.?)|S\.)\s*($n)((?:\s*(?:,|and|&)\s*$n)*)(?:,?\s*(?i:of\s+)?(?i:the\s+)?($act|$abbr))?/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $actName = isset($match[3]) && $match[3] !== '' ? trim($match[3]) : null;
            foreach ($this->numbers($match[1].($match[2] ?? '')) as $section) {
                $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => $actName, 'section' => $section, 'citation' => null, 'parties' => null]);
            }
        }
        // BNS Section 103 · IPC s. 302
        preg_match_all("/\b($abbr)\s+(?:(?i:section|sec\.)|S\.|s\.)\s*($n)/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => trim($match[1]), 'section' => trim($match[2]), 'citation' => null, 'parties' => null]);
        }
        // Article 21 (of the Constitution)
        preg_match_all("/\b(?:(?i:articles?)|Art\.)\s*($n)(?i:\s+of\s+the\s+Constitution(?:\s+of\s+India)?)?/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => 'Constitution of India', 'section' => trim($match[1]), 'citation' => null, 'parties' => null]);
        }
        // धारा 103 भारतीय न्याय संहिता · धारा 302 IPC
        preg_match_all("/धारा\s*($n)(?:\s*,?\s*($hindiAct|$abbr|$act))?/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => isset($match[2]) && $match[2] !== '' ? $this->hindiAct($match[2]) : null, 'section' => trim($match[1]), 'citation' => null, 'parties' => null]);
        }
        // भारतीय न्याय संहिता की धारा 103
        preg_match_all("/($hindiAct|$abbr|$act)\s*(?:,?\s*\d{4})?\s*(?:की|के)\s+धारा\s*($n)/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => $this->hindiAct($match[1]), 'section' => trim($match[2]), 'citation' => null, 'parties' => null]);
        }
        // Hindi in Roman script: dhara 302 IPC · IPC ki dhara 302 · anuchhed 21
        preg_match_all("/\b[Dd]haa?raa?\s*($n)(?:\s*,?\s*($abbr|$act))?/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => isset($match[2]) && $match[2] !== '' ? trim($match[2]) : null, 'section' => trim($match[1]), 'citation' => null, 'parties' => null]);
        }
        preg_match_all("/\b($abbr|$act)\s+(?:ki|ke|kee)\s+[Dd]haa?raa?\s*($n)/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => trim($match[1]), 'section' => trim($match[2]), 'citation' => null, 'parties' => null]);
        }
        preg_match_all("/\b[Aa]nuchh?ed\s*($n)/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => 'Constitution of India', 'section' => trim($match[1]), 'citation' => null, 'parties' => null]);
        }
        // अनुच्छेद 21
        preg_match_all("/अनुच्छेद\s*($n)/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $add(['text' => trim($match[0]), 'kind' => 'statute', 'act' => 'Constitution of India', 'section' => trim($match[1]), 'citation' => null, 'parties' => null]);
        }

        foreach (self::REPORTERS as $pattern) {
            preg_match_all("/$pattern/u", $text, $m);
            foreach ($m[0] as $citation) {
                $add(['text' => trim($citation), 'kind' => 'judgment', 'act' => null, 'section' => null, 'citation' => trim($citation), 'parties' => null]);
            }
        }

        $party = self::PARTY;
        preg_match_all("/\b($party)\s+(?:v\.|vs\.?|versus|बनाम)\s+($party)/u", $text, $m, PREG_SET_ORDER);
        foreach ($m as $match) {
            $first = $this->trimParty($match[1]);
            $second = $this->trimTrailing($match[2]);
            if ($first === '' || $second === '' || mb_strlen($first) < 2 || mb_strlen($second) < 2) {
                continue;
            }
            $add(['text' => $first.' v. '.$second, 'kind' => 'judgment', 'act' => null, 'section' => null, 'citation' => null, 'parties' => [$first, $second]]);
        }

        // "BNS Section 103" also matches "Section 103" alone: keep only the reference with its act.
        $found = array_filter($found, fn (array $item) => $item['kind'] !== 'statute' || $item['act'] !== null || ! array_filter(
            $found,
            fn (array $other) => $other !== $item && $other['kind'] === 'statute' && $other['act'] !== null
                && $other['section'] === $item['section'] && str_contains($other['text'], $item['text']),
        ));

        return array_values($found);
    }

    /** @return list<string> "103, 104 and 105(2)" → ["103", "104", "105(2)"] */
    private function numbers(string $list): array
    {
        $parts = preg_split('/\s*(?:,|and|&)\s*/u', trim($list)) ?: [];

        return array_values(array_filter(array_map(fn ($p) => (string) preg_replace('/\s+/u', '', $p), $parts)));
    }

    /** "अपराध भारतीय न्याय संहिता" → "भारतीय न्याय संहिता" (a known act name at the end wins over leading words). */
    private function hindiAct(string $act): string
    {
        $act = trim($act);
        foreach (array_keys(ActNames::ABBREVIATIONS) as $name) {
            if (preg_match('/\p{Devanagari}/u', $name) && str_ends_with($act, $name)) {
                return $name;
            }
        }

        return $act;
    }

    private function trimParty(string $party): string
    {
        $words = preg_split('/\s+/u', trim($party)) ?: [];
        while ($words !== [] && in_array(mb_strtolower(rtrim($words[0], '.,')), self::LEADING_WORDS, true)) {
            array_shift($words);
        }

        return $this->trimTrailing(implode(' ', $words));
    }

    /** "State of Bihar and" → "State of Bihar". */
    private function trimTrailing(string $party): string
    {
        $words = preg_split('/\s+/u', trim($party, " \t.,&@")) ?: [];
        while ($words !== [] && in_array(mb_strtolower(rtrim((string) end($words), '.,')), self::TRAILING_WORDS, true)) {
            array_pop($words);
        }

        return trim(implode(' ', $words), " \t.,&@");
    }
}

<?php

namespace App\Services\Ai\Legal;

use App\Enums\AiAction;
use App\Models\LegalSource;
use Carbon\CarbonInterface;

/**
 * The wording of a provision comes from the reference library or not at all
 * (docs/LEGAL_KNOWLEDGE_BASE.md "Never fabricated").
 *
 * A language model asked "what does section 210 say?" answers something even
 * when it has no text to read. So before a general question reaches the model,
 * this guard looks at the provisions it names. When the question only asks
 * what a provision says (or is the "explain a law section" task) and the
 * library holds the text of none of them, the server answers itself — which
 * act, where its official text is, whether it was repealed — and the model is
 * not called. For any other question it returns notes telling the model which
 * provisions it has no text of.
 */
final class ProvisionGuard
{
    /** `ai_messages.provider` of an answer written by the server from the library, not by a model. */
    public const PROVIDER = 'library';

    public const HELD = 'held';

    public const NO_ACT = 'no_act';

    public const UNKNOWN_ACT = 'unknown_act';

    public const LINK_ONLY = 'link_only';

    public const SECTION_MISSING = 'section_missing';

    /** Words of a question that only ask what a provision says (English, Hindi, Hindi in Roman script). */
    private const FILLER = [
        'what', 'whats', 'is', 'are', 'was', 'were', 'does', 'do', 'did', 'say', 'says', 'said', 'state', 'states', 'stated', 'about', 'tell', 'me', 'us',
        'explain', 'define', 'describe', 'meaning', 'mean', 'means', 'text', 'wording', 'words', 'of', 'the', 'in', 'under', 'on', 'a', 'an', 'please', 'give',
        'show', 'read', 'provide', 'provides', 'provision', 'provisions', 'section', 'sections', 'sec', 'article', 'articles', 'act', 'law', 'code', 'punishment',
        'penalty', 'offence', 'offense', 'ingredients', 'essentials', 'definition', 'bare', 'full', 'exact', 'exactly', 'and', 'or', 'with', 'for', 'to', 'i',
        'want', 'know', 'need', 'can', 'could', 'you', 'how', 'much', 'still', 'force', 'that', 'this', 'it', 'its', 'which', 'there', 'be', 'by', 'summary',
        'summarise', 'summarize', 'brief', 'briefly', 'short', 'detail', 'details', 'detailed', 'simple', 'terms', 'language', 'hindi', 'english', 'now',
        'kya', 'hai', 'hain', 'h', 'hota', 'hoti', 'hote', 'batao', 'bataiye', 'bataye', 'bataen', 'bata', 'do', 'dijiye', 'samjhao', 'samjhaiye', 'samjhaye',
        'ke', 'ki', 'ka', 'ko', 'mein', 'me', 'mai', 'baare', 'bare', 'saza', 'sazaa', 'kitni', 'kitna', 'kaun', 'kaunsi', 'konsi', 'kahti', 'kehti', 'kehta',
        'matlab', 'arth', 'dhara', 'dhaara', 'anuched', 'anuchhed', 'adhiniyam', 'kanoon', 'kanun', 'mujhe', 'hume', 'hamein', 'se', 'aur', 'ya', 'par', 'pe',
        'क्या', 'है', 'हैं', 'होता', 'होती', 'होते', 'बताइए', 'बताइये', 'बताओ', 'बताएं', 'बताएँ', 'समझाइए', 'समझाइये', 'समझाओ', 'समझाएं', 'के', 'की', 'का', 'को', 'में',
        'बारे', 'सज़ा', 'सजा', 'कितनी', 'कितना', 'परिभाषा', 'कहती', 'कहता', 'अर्थ', 'मतलब', 'धारा', 'अनुच्छेद', 'अधिनियम', 'कानून', 'क़ानून', 'मुझे', 'हमें', 'से', 'और',
        'या', 'पर', 'कृपया', 'प्रावधान', 'दंड', 'दण्ड', 'संक्षेप', 'विस्तार', 'अंतर्गत', 'तहत', 'कौन', 'कौनसी', 'सी', 'लिखा', 'कहा', 'गया',
    ];

    public function __construct(private readonly LegalLibrary $library) {}

    public static function strict(): bool
    {
        return (bool) config('legalworkspace.ai.library.strict_statutes', true);
    }

    /**
     * @param  array<string, string>  $params
     * @return array{direct: ?string, notes: list<string>}
     */
    public function check(?string $content, ?AiAction $action, array $params, string $language): array
    {
        if (! self::strict()) {
            return ['direct' => null, 'notes' => []];
        }

        $content = trim((string) $content);
        $explain = $action === AiAction::ExplainLaw;
        $provisions = $explain
            ? [$this->classify(trim((string) ($params['act'] ?? '')) ?: null, trim((string) ($params['section'] ?? '')), false, null)]
            : $this->provisionsIn($content);
        $provisions = array_values(array_filter($provisions, fn (array $p) => $p['number'] !== ''));
        if ($provisions === []) {
            return ['direct' => null, 'notes' => []];
        }

        $missing = array_values(array_filter($provisions, fn (array $p) => $p['state'] !== self::HELD));
        if ($missing === []) {
            return ['direct' => null, 'notes' => []];
        }

        if (count($missing) === count($provisions) && ($explain || $this->onlyAsksWhatItSays($content, $provisions))) {
            return ['direct' => $this->answer($missing, $language), 'notes' => []];
        }

        return ['direct' => null, 'notes' => array_map(fn (array $p) => 'The reference library holds no text of '.$this->label($p, 'en')
            .': do not state, quote or paraphrase what it says, do not give its punishment or ingredients from memory; say that the library does not hold its text.', $missing)];
    }

    /** @return list<array<string, mixed>> */
    private function provisionsIn(string $content): array
    {
        if ($content === '') {
            return [];
        }
        $mentioned = $this->library->actsMentionedIn($content);
        $named = $this->actNamedIn($content);
        $found = [];
        foreach ((new CitationExtractor)->extract($content) as $reference) {
            if ($reference['kind'] !== 'statute' || $reference['section'] === null) {
                continue;
            }
            $act = $reference['act'];
            $source = $act !== null ? $this->library->findAct($act) : null;
            if ($source === null && count($mentioned) === 1) {
                // "what does section 138 of the negotiable instruments act say": the act is named without capitals.
                $source = $mentioned[0];
            }
            $article = (bool) preg_match('/^\s*(?:art|अनुच्छेद|anuch)/iu', $reference['text']);
            $provision = $this->classify($act ?? $named, $reference['section'], $article, $source);
            $provision['text'] = $reference['text'];
            $found[$provision['state'].'|'.($provision['act']?->id ?? $provision['name']).'|'.$provision['number']] ??= $provision;
            if (count($found) >= 4) {
                break;
            }
        }

        return array_values($found);
    }

    /** @return array{state: string, act: ?LegalSource, name: ?string, number: string, article: bool, text: string} */
    private function classify(?string $name, string $number, bool $article, ?LegalSource $source): array
    {
        $source ??= $name !== null ? $this->library->findAct($name) : null;
        $state = match (true) {
            $source === null => $name === null ? self::NO_ACT : self::UNKNOWN_ACT,
            ! $source->hasText() => self::LINK_ONLY,
            $this->library->findSection($source, $number) === null => self::SECTION_MISSING,
            default => self::HELD,
        };

        return [
            'state' => $state,
            'act' => $source,
            'name' => $name,
            'number' => $number,
            'article' => $article || ($source !== null && ActNames::normalize($source->title) === 'constitution of india'),
            'text' => '',
        ];
    }

    /** "… of the limitation act, 1963" → "limitation act, 1963" (an act named without capitals). */
    private function actNamedIn(string $content): ?string
    {
        if (preg_match('/\b(?:of|under|in)\s+(?:the\s+)?((?:[\p{L}&]+\s+){1,7}(?:act|code|sanhita|adhiniyam))\b(,?\s*(?:18|19|20)\d{2})?/iu', $content, $m)) {
            return trim($m[1].($m[2] ?? ''));
        }

        return null;
    }

    /**
     * True when, without the provisions and act names, nothing but question
     * words is left ("dhara 210 kya hai", "What does section 138 of the NI Act say?").
     *
     * @param  list<array<string, mixed>>  $provisions
     */
    private function onlyAsksWhatItSays(string $content, array $provisions): bool
    {
        $rest = ' '.LegalLibrary::partyKey($content).' ';
        $remove = [];
        foreach ($provisions as $provision) {
            $remove[] = LegalLibrary::partyKey((string) $provision['text']);
            $remove[] = LegalLibrary::partyKey((string) ($provision['name'] ?? ''));
            if ($provision['act'] !== null) {
                $remove[] = LegalLibrary::partyKey($provision['act']->title);
                foreach (ActNames::namesOf($provision['act']->title, $provision['act']->short_name, $provision['act']->aliases) as $name) {
                    $remove[] = LegalLibrary::partyKey($name);
                }
            }
        }
        $remove = array_values(array_unique(array_filter($remove, fn (string $r) => mb_strlen($r) >= 2)));
        usort($remove, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        foreach ($remove as $phrase) {
            $rest = str_replace(' '.$phrase.' ', ' ', $rest);
        }

        $words = array_filter(
            preg_split('/\s+/u', trim($rest)) ?: [],
            fn (string $word) => $word !== '' && mb_strlen($word) > 1 && ! is_numeric($word) && ! in_array($word, self::FILLER, true),
        );

        return count($words) <= 2;
    }

    /** @param  list<array<string, mixed>>  $missing */
    private function answer(array $missing, string $language): string
    {
        $t = fn (string $key, array $replace = []) => __('ai.library_answer.'.$key, $replace, $language);
        $date = fn (CarbonInterface $day) => $day->locale($language)->translatedFormat('j F Y');
        $lines = [$t('intro')];
        $told = [];
        foreach ($missing as $provision) {
            $act = $provision['act'];
            $label = $this->label($provision, $language);
            $lines[] = match ($provision['state']) {
                self::NO_ACT => $t('no_act', ['provision' => $label]),
                self::UNKNOWN_ACT => $t('unknown_act', ['provision' => $label, 'act' => (string) $provision['name']]),
                self::LINK_ONLY => $t('link_only', ['provision' => $label, 'title' => $act->title, 'url' => (string) $act->source_url]),
                default => $t('section_missing', ['provision' => $label, 'title' => $act->title, 'url' => (string) $act->source_url]),
            };
            if ($act !== null && ! isset($told[$act->id])) {
                $told[$act->id] = true;
                $status = $this->status($act, $t, $date);
                if ($status !== null) {
                    $lines[] = $status;
                }
            }
        }
        $lines[] = $t('closing');

        return implode("\n\n", $lines);
    }

    /**
     * @param  callable(string, array<string, string>=): string  $t
     * @param  callable(CarbonInterface): string  $date
     */
    private function status(LegalSource $act, callable $t, callable $date): ?string
    {
        if ($act->isRepealed()) {
            $on = $act->repealed_on !== null ? $date($act->repealed_on) : null;

            return match (true) {
                $on !== null && $act->repealed_by !== null => $t('repealed_on_by', ['title' => $act->title, 'date' => $on, 'by' => $act->repealed_by]),
                $on !== null => $t('repealed_on', ['title' => $act->title, 'date' => $on]),
                $act->repealed_by !== null => $t('repealed_by', ['title' => $act->title, 'by' => $act->repealed_by]),
                default => $t('repealed_plain', ['title' => $act->title]),
            };
        }

        return $act->commenced_on !== null ? $t('in_force_since', ['title' => $act->title, 'date' => $date($act->commenced_on)]) : null;
    }

    /**
     * "Section 302 of The Indian Penal Code, 1860" / "The Indian Penal Code, 1860 की धारा 302":
     * written so that the citation check finds the act and adds what the library knows about it.
     *
     * @param  array<string, mixed>  $provision
     */
    private function label(array $provision, string $language): string
    {
        $number = (string) $provision['number'];
        $act = $provision['act']?->title ?? ($provision['state'] === self::UNKNOWN_ACT ? null : $provision['name']);
        if ($provision['article']) {
            return ($language === 'hi' ? 'अनुच्छेद ' : 'Article ').$number;
        }
        if ($language === 'hi') {
            return $act !== null ? "{$act} की धारा {$number}" : "धारा {$number}";
        }

        return $act !== null ? "Section {$number} of {$act}" : "Section {$number}";
    }
}

<?php

namespace App\Services\Ai;

use Closure;

/**
 * What one assistant turn is grounded on (Phase 10): the context text given to
 * the model with the question, the sources shown to the user, and the case
 * documents citations may be checked against (loaded only when needed).
 *
 * `direct` is an answer the server writes itself instead of calling a model
 * (ProvisionGuard: a provision whose text the library does not hold).
 * `labels` are the library texts given as "[Library n]": the model cites the
 * label and the server writes the exact title and citation in its place.
 */
final class AiGrounding
{
    /**
     * @param  list<array<string, mixed>>  $sources
     * @param  Closure(): list<array{uuid: string, title: string, text: string}>  $documents
     * @param  array<int, array{full: string, short: string, head?: string}>  $labels
     */
    public function __construct(
        public readonly string $context,
        public readonly array $sources,
        public readonly bool $partial,
        public readonly ?string $searchMode,
        public readonly Closure $documents,
        public readonly ?string $direct = null,
        public readonly array $labels = [],
    ) {}

    /**
     * "[Library 2]" → "(Title, 2024 INSC 790)" the first time, "(2024 INSC 790)"
     * after that. A label that was not given is removed: the model cannot
     * point at a text it did not receive.
     */
    public function expandLabels(string $text): string
    {
        if ($this->labels === [] || ! preg_match('/Library|लाइब्रेरी|पुस्तकालय/iu', $text)) {
            return $text;
        }
        // A model that copies the heading of a text after its label ("[Library 2] A v. B (2024 INSC 1; …)"): keep the label only.
        foreach ($this->labels as $n => $label) {
            if (($label['head'] ?? '') !== '') {
                $text = (string) preg_replace('/([\[(（]\s*(?:Library|लाइब्रेरी|पुस्तकालय)\s*'.$n.'\s*[\])）]?)\s*'.preg_quote($label['head'], '/').'/iu', '$1', $text);
            }
        }
        $seen = [];
        $reference = function (array $numbers) use (&$seen): array {
            $out = [];
            foreach ($numbers as $n) {
                $n = (int) $n;
                if (! isset($this->labels[$n])) {
                    continue;
                }
                $out[] = isset($seen[$n]) ? $this->labels[$n]['short'] : $this->labels[$n]['full'];
                $seen[$n] = true;
            }

            return array_values(array_unique($out));
        };
        $word = '(?:Library|लाइब्रेरी|पुस्तकालय)';
        $list = '\d{1,2}(?:\s*(?:,|;|and|&|और|तथा)\s*(?:'.$word.'\s*)?\d{1,2})*';

        // [Library 1] · (Library 1, 2) · [Library 1 and Library 3]
        $text = (string) preg_replace_callback('/\s*[\[(（]\s*'.$word.'\s*('.$list.')\s*[\])）]?/iu', function (array $m) use ($reference) {
            preg_match_all('/\d+/', $m[1], $n);
            $out = $reference($n[0]);

            return $out === [] ? '' : ' ('.implode('; ', $out).')';
        }, $text);

        // "according to Library 1"
        return (string) preg_replace_callback('/\b'.$word.'\s*(\d{1,2})\b/iu', function (array $m) use ($reference) {
            $out = $reference([$m[1]]);

            return $out === [] ? '' : $out[0];
        }, $text);
    }

    public static function none(): self
    {
        return new self('', [], false, null, fn () => []);
    }
}

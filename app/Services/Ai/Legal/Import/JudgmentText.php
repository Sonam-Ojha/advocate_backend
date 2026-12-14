<?php

namespace App\Services\Ai\Legal\Import;

use Smalot\PdfParser\Parser as PdfParser;
use Throwable;

/**
 * Turns a judgment PDF into text and checks that the text really is the
 * judgment its metadata describes. An import is refused (never "marked
 * imported") when the PDF has no usable text layer or the text does not
 * mention the citation, case number or parties it should.
 */
class JudgmentText
{
    /** @return array{text: string, pages: int} */
    public function fromPdf(string $bytes): array
    {
        try {
            $pdf = (new PdfParser)->parseContent($bytes);
            $pages = count($pdf->getPages());
            $text = $pdf->getText();
        } catch (Throwable) {
            throw new LegalImportException(LegalImportException::PDF_UNREADABLE);
        }

        $text = self::clean($text);
        $min = (int) config('legalworkspace.ai.library.open_data.min_text_characters', 500);
        if (preg_match_all('/[\p{L}\p{N}]/u', $text) < $min) {
            // Scanned pages without a text layer: there is nothing to verify citations against.
            throw new LegalImportException(LegalImportException::TEXT_TOO_SHORT);
        }

        return ['text' => $text, 'pages' => $pages];
    }

    /**
     * The text must mention one of the identifiers (citation, case number) or
     * most of the distinctive words of the title.
     *
     * @param  list<string>  $identifiers
     */
    public function assertMatches(string $text, array $identifiers, string $title): void
    {
        $haystack = self::compact($text);
        foreach ($identifiers as $identifier) {
            $needle = self::compact($identifier);
            if (mb_strlen($needle) >= 6 && str_contains($haystack, $needle)) {
                return;
            }
        }

        preg_match_all('/[\p{L}]{4,}/u', mb_strtolower($title), $m);
        $words = array_values(array_unique(array_diff($m[0], ['versus', 'state', 'union', 'india', 'others', 'another', 'shri', 'smt', 'through', 'with'])));
        if ($words !== []) {
            $hits = count(array_filter($words, fn (string $w) => str_contains($haystack, $w)));
            if ($hits / count($words) >= 0.6) {
                return;
            }
        }

        throw new LegalImportException(LegalImportException::TEXT_MISMATCH);
    }

    /** Whether the text states this date ("08.02.2024", "8/2/2024", "February 8, 2024", "8th February 2024"). */
    public static function mentionsDate(string $text, string $date): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) {
            return false;
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $name = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'][$month - 1];
        $patterns = [
            "/(?<!\d)0?{$day}\s*[.\/-]\s*0?{$month}\s*[.\/-]\s*{$year}(?!\d)/",
            "/{$name}\s+0?{$day}(?:st|nd|rd|th)?\s*,?\s*{$year}/i",
            "/(?<!\d)0?{$day}(?:st|nd|rd|th)?\s+(?:day\s+of\s+)?{$name}\s*,?\s*{$year}/i",
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }

        return false;
    }

    public static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}", "\t"], ["\n", "\n", ' ', ' '], $text);
        $text = (string) preg_replace('/[^\P{C}\n]+/u', '', $text);
        $text = (string) preg_replace('/ {2,}/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/u', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/u', "\n\n", $text));
    }

    /** Lower-case letters and digits only: "2024 INSC 735" → "2024insc735". */
    public static function compact(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    }
}

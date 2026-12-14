<?php

namespace App\Services\Ai\Legal;

use Closure;

/**
 * Passes a streamed answer on without ever showing a reference from memory
 * (ReferenceGuard). Text goes out a few words behind the model; once the
 * current sentence starts to look like a reference ("Section …", "… v. …",
 * a year in brackets) the rest of it is held until the sentence is complete
 * and has been checked. A refused sentence is dropped together with the rest
 * of its line, exactly as in the stored answer.
 */
final class ReferenceStream
{
    /** Characters kept back, so the first party of "A v. B" is still unsent when "v." arrives. */
    private const LAG = 60;

    private const TRIGGER = '/(?i:\bsections?\b|\bsec\.|\bu\/s|\barticles?\b|\bart\.|\bdhaa?ra\b|\banuchh?ed\b|\bv\.|\bvs\b|\bversus\b|\bAIR\b|\bSCC\b|\bINSC\b|\bSCR\b)|धारा|अनुच्छेद|बनाम|विरुद्ध|वी\.|\bS\.\s*\d|[(\[]\d{4}[)\]]|(?<!\d)(?:18|19|20)\d{2}(?!\d)/u';

    /** The line so far (a reference is judged with what stands before it on the line). */
    private string $line = '';

    /** The unfinished sentence. */
    private string $sentence = '';

    /** How many characters of the unfinished sentence were already passed on. */
    private int $shown = 0;

    private bool $held = false;

    private bool $lineRefused = false;

    /**
     * @param  Closure(string): bool  $allows  whether a complete sentence may be shown
     * @param  Closure(string): void  $emit
     */
    public function __construct(private readonly Closure $allows, private readonly Closure $emit) {}

    public function write(string $text): void
    {
        $this->sentence .= $text;
        $parts = ReferenceGuard::sentences($this->sentence);
        // Every part but the last is a complete sentence; the last one may still grow.
        $last = array_pop($parts) ?? '';
        if (str_ends_with($last, "\n")) {
            $parts[] = $last;
            $last = '';
        }
        foreach ($parts as $complete) {
            $this->finish($complete);
        }
        $this->sentence = $last;

        if ($this->lineRefused || $this->held || $last === '') {
            return;
        }
        if (preg_match(self::TRIGGER, $last) === 1) {
            $this->held = true;

            return;
        }
        $upTo = mb_strlen($last) - self::LAG;
        if ($upTo > $this->shown) {
            ($this->emit)(mb_substr($last, $this->shown, $upTo - $this->shown));
            $this->shown = $upTo;
        }
    }

    public function end(): void
    {
        if ($this->sentence !== '') {
            $this->finish($this->sentence);
            $this->sentence = '';
        }
    }

    private function finish(string $sentence): void
    {
        if (! $this->lineRefused) {
            if (($this->allows)($sentence)) {
                $rest = mb_substr($sentence, $this->shown);
                if ($rest !== '') {
                    ($this->emit)($rest);
                }
            } else {
                $this->lineRefused = true;
                if ($this->shown > 0 || $this->line !== '') {
                    ($this->emit)("\n");
                }
            }
        }
        $this->line .= $sentence;
        $this->shown = 0;
        $this->held = false;
        if (str_ends_with($sentence, "\n")) {
            $this->line = '';
            $this->lineRefused = false;
        }
    }
}

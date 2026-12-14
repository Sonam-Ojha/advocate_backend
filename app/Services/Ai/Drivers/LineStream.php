<?php

namespace App\Services\Ai\Drivers;

use Psr\Http\Message\StreamInterface;

/** Reads a streamed HTTP body line by line (NDJSON from Ollama, SSE from OpenAI). */
final class LineStream
{
    /** @param  callable(string): void  $onLine  receives each non-empty line without its line break */
    public static function each(StreamInterface $body, callable $onLine): void
    {
        $buffer = '';
        while (! $body->eof()) {
            $chunk = $body->read(8192);
            if ($chunk === '') {
                continue;
            }
            $buffer .= $chunk;
            while (($position = strpos($buffer, "\n")) !== false) {
                $line = rtrim(substr($buffer, 0, $position), "\r");
                $buffer = substr($buffer, $position + 1);
                if ($line !== '') {
                    $onLine($line);
                }
            }
        }
        $line = trim($buffer);
        if ($line !== '') {
            $onLine($line);
        }
    }
}

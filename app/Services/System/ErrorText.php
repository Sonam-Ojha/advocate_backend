<?php

namespace App\Services\System;

/**
 * Cleaning of error text before it is stored (Phase 19, D9): emails, phone-like and long digit runs, uuids, tokens, secrets written
 * as `key=value`, and query strings are removed; whitespace is collapsed; at most 500 characters. Used for server exceptions and
 * for crash reports from the website and the app alike.
 */
final class ErrorText
{
    public const MAX = 500;

    public static function clean(?string $text, int $max = self::MAX): string
    {
        $text = (string) $text;
        if ($text === '') {
            return '';
        }
        $text = mb_substr($text, 0, 4000);
        $patterns = [
            // Query strings of URLs and paths (`/path?x=1` → `/path`), then any leftover `?a=b&c=d`.
            '~(\b[a-z][a-z0-9+.-]*://[^\s?#\'"()]*|/[^\s?#\'"()]*)\?[^\s\'"()]*~i' => '$1',
            '~\?[A-Za-z0-9_.%-]+=[^\s\'"()]*~' => '',
            '~[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}~' => '[email]',
            '~\bbearer\s+[^\s\'"]+~i' => 'Bearer [token]',
            '~\b(password|passwd|pwd|token|secret|api[_-]?key|key|otp|code|authorization|cookie|session)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&]+)~i' => '$1$2[hidden]',
            '~\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b~i' => '[uuid]',
            // Long token-like strings (letters and digits mixed, 20+ characters).
            '~\b(?=[A-Za-z0-9_+/=-]*\d)(?=[A-Za-z0-9_+/=-]*[A-Za-z])[A-Za-z0-9_+/=-]{20,}~' => '[token]',
            // Phone-like and long digit runs (6+ digits, spaces / dashes / dots / brackets allowed between them).
            '~\+?\d(?:[\s().-]*\d){5,}~' => '[number]',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }
        $text = trim((string) preg_replace('~\s+~u', ' ', $text));

        return mb_substr($text, 0, $max);
    }

    /** The message with every remaining number replaced, so messages that differ only in numbers group together. */
    public static function shape(string $cleaned): string
    {
        return (string) preg_replace('~\d+~', '#', $cleaned);
    }

    /** A client route without ids: uuids, numbers and long tokens become `:id`; no query string or fragment. */
    public static function route(?string $route): ?string
    {
        if ($route === null || trim($route) === '') {
            return null;
        }
        $route = (string) preg_replace('~[?#].*$~', '', trim($route));
        $segments = array_map(function (string $segment) {
            return preg_match('~^([0-9a-f-]{16,}|\d+|[A-Za-z0-9_-]{20,})$~i', $segment) === 1 || str_contains($segment, '@') ? ':id' : $segment;
        }, explode('/', $route));

        return mb_substr(implode('/', $segments), 0, 150);
    }
}

<?php

namespace App\Services\Ai\Legal;

/**
 * Normalizes act names so that "the Bharatiya Nyaya Sanhita, 2023", "BNS" and
 * "भारतीय न्याय संहिता" can be matched against a library act's title, short
 * name or aliases. The abbreviations below only expand common short forms
 * into names; whether an act counts as verified still depends on the library.
 */
final class ActNames
{
    /** Common short forms → full names (normalized). */
    public const ABBREVIATIONS = [
        'bns' => 'bharatiya nyaya sanhita',
        'bnss' => 'bharatiya nagarik suraksha sanhita',
        'bsa' => 'bharatiya sakshya adhiniyam',
        'ipc' => 'indian penal code',
        'crpc' => 'code of criminal procedure',
        'cr pc' => 'code of criminal procedure',
        'cr p c' => 'code of criminal procedure',
        'c p c' => 'code of civil procedure',
        'cpc' => 'code of civil procedure',
        'iea' => 'indian evidence act',
        'ni act' => 'negotiable instruments act',
        'constitution' => 'constitution of india',
        'the constitution' => 'constitution of india',
        'भारतीय न्याय संहिता' => 'bharatiya nyaya sanhita',
        'भारतीय नागरिक सुरक्षा संहिता' => 'bharatiya nagarik suraksha sanhita',
        'भारतीय साक्ष्य अधिनियम' => 'bharatiya sakshya adhiniyam',
        'भारतीय दंड संहिता' => 'indian penal code',
        'दंड प्रक्रिया संहिता' => 'code of criminal procedure',
        'सिविल प्रक्रिया संहिता' => 'code of civil procedure',
        'संविधान' => 'constitution of india',
        'भारत का संविधान' => 'constitution of india',
    ];

    /** "The Bharatiya Nyaya Sanhita, 2023" → "bharatiya nyaya sanhita". */
    public static function normalize(?string $name): string
    {
        $name = mb_strtolower(trim((string) $name));
        $name = str_replace(['.', ',', '(', ')', '’', "'", '-'], ' ', $name);
        $name = (string) preg_replace('/\b(18|19|20)\d{2}\b/u', ' ', $name);
        $name = (string) preg_replace('/^(the)\s+/u', '', trim((string) preg_replace('/\s+/u', ' ', $name)));
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return self::ABBREVIATIONS[$name] ?? $name;
    }

    /**
     * All normalized names an act answers to.
     *
     * @param  array<int, string>|null  $aliases
     * @return list<string>
     */
    public static function namesOf(string $title, ?string $shortName, ?array $aliases): array
    {
        $names = [self::normalize($title)];
        if ($shortName !== null && $shortName !== '') {
            $names[] = self::normalize($shortName);
            $names[] = mb_strtolower(trim($shortName));
        }
        foreach ($aliases ?? [] as $alias) {
            $names[] = self::normalize((string) $alias);
        }

        return array_values(array_unique(array_filter($names)));
    }
}

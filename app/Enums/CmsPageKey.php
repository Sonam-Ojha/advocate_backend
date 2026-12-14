<?php

namespace App\Enums;

/**
 * Content pages managed in the CMS (Phase 16, D10). Community guidelines are not here: they live in the Phase 14 moderation
 * guidelines. Privacy and terms are policies: publishing them needs `cms.approve` and a fresh re-authentication.
 */
enum CmsPageKey: string
{
    case Faq = 'faq';
    case Help = 'help';
    case About = 'about';
    case Contact = 'contact';
    case Privacy = 'privacy';
    case Terms = 'terms';
    case Instructions = 'instructions';
    case Disclaimer = 'disclaimer';

    public function isPolicy(): bool
    {
        return $this === self::Privacy || $this === self::Terms;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

<?php

namespace App\Enums;

/** Subject area of a legal library entry (Phase 16), set by a library admin; labels in `admin_legal.categories`. */
enum LegalCategory: string
{
    case Constitutional = 'constitutional';
    case Criminal = 'criminal';
    case Civil = 'civil';
    case Family = 'family';
    case Property = 'property';
    case Corporate = 'corporate';
    case Taxation = 'taxation';
    case Labour = 'labour';
    case Consumer = 'consumer';
    case Cyber = 'cyber';
    case Evidence = 'evidence';
    case Procedure = 'procedure';
    case Other = 'other';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

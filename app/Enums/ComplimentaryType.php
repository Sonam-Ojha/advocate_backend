<?php

namespace App\Enums;

/** Free access granted by the Super Admin (Phase 11). */
enum ComplimentaryType: string
{
    case Lifetime = 'lifetime';
    case Temporary = 'temporary';
}

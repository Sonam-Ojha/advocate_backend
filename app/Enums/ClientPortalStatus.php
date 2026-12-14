<?php

namespace App\Enums;

/** Derived from the client's account link and latest invitation (not stored). */
enum ClientPortalStatus: string
{
    case None = 'none';
    case Invited = 'invited';
    case Expired = 'expired';
    case Linked = 'linked';
}

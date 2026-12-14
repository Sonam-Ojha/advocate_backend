<?php

namespace App\Enums;

/** Phase 16 (docs/ADMIN_ROLES_AND_PERMISSIONS.md). */
enum AdminStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Revoked = 'revoked';
}

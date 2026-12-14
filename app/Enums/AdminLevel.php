<?php

namespace App\Enums;

/** Phase 16 (docs/ADMIN_ROLES_AND_PERMISSIONS.md). */
enum AdminLevel: string
{
    case Owner = 'owner';
    case Admin = 'admin';
}

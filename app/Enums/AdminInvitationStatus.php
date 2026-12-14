<?php

namespace App\Enums;

/** Phase 16 (docs/ADMIN_ROLES_AND_PERMISSIONS.md). */
enum AdminInvitationStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}

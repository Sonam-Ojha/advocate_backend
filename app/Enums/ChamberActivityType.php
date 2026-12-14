<?php

namespace App\Enums;

/**
 * Chamber audit log entries (chamber_activities). Stored as keys with
 * key/value properties; clients translate them.
 */
enum ChamberActivityType: string
{
    case ChamberCreated = 'chamber_created';
    case ChamberUpdated = 'chamber_updated';
    case MemberInvited = 'member_invited';
    case InvitationCancelled = 'invitation_cancelled';
    case InvitationAccepted = 'invitation_accepted';
    case InvitationRejected = 'invitation_rejected';
    case InvitationExpired = 'invitation_expired';
    case MemberRoleChanged = 'member_role_changed';
    case MemberPermissionsChanged = 'member_permissions_changed';
    case RolePermissionsChanged = 'role_permissions_changed';
    case RolePermissionsReset = 'role_permissions_reset';
    case MemberRemoved = 'member_removed';
    case MemberLeft = 'member_left';
    case CaseAssigned = 'case_assigned';
    case ClientAssigned = 'client_assigned';
    case HearingAssigned = 'hearing_assigned';
    case TaskAssigned = 'task_assigned';
}

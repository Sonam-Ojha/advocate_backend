<?php

namespace App\Enums;

/**
 * Who in the practice may open a document (on top of case access).
 *   case_team:  everyone who can open the case (responsible advocate, owners, admins).
 *   restricted: only the uploader and the practice's owners and admins; never shared with clients.
 */
enum DocumentAccessLevel: string
{
    case CaseTeam = 'case_team';
    case Restricted = 'restricted';
}

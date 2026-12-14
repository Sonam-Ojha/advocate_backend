<?php

namespace App\Enums;

/**
 * Where a matter stands in the advocate's practice.
 *  - active:  being worked on / listed before the court
 *  - pending: waiting (filing, adjournment sine die, stay, reserved order)
 *  - closed:  disposed, withdrawn or settled
 * Keep in sync with frontend/src/features/cases/types.ts and the app copy.
 */
enum CaseStatus: string
{
    case Active = 'active';
    case Pending = 'pending';
    case Closed = 'closed';
}

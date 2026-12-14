<?php

namespace App\Enums;

/** A line of a case's court record: a hearing that took place, or an order. */
enum CourtEntryKind: string
{
    case Hearing = 'hearing';
    case Order = 'order';
}

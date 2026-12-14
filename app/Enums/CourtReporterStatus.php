<?php

namespace App\Enums;

/** A Super Admin's decision about one advocate's reports to the court room board. */
enum CourtReporterStatus: string
{
    case Approved = 'approved';
    case Blocked = 'blocked';
}

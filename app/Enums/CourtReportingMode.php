<?php

namespace App\Enums;

/** Who may report to the court room board. */
enum CourtReportingMode: string
{
    /** Every advocate, except those a Super Admin blocked. */
    case All = 'all';
    /** Only advocates a Super Admin approved. */
    case Approved = 'approved';
}

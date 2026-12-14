<?php

namespace App\Enums;

/**
 * Where a piece of court information came from. Clients show it on every
 * record, so official court data is never confused with what people typed.
 */
enum CourtDataSource: string
{
    /** Returned by an authorized court data provider. */
    case Official = 'official';
    /** Made-up data of the development sandbox. */
    case Sandbox = 'sandbox';
    /** Entered by an advocate of the practice for their own case. */
    case Manual = 'manual';
    /** Reported by an advocate to the shared court room board. */
    case Community = 'community';
}

<?php

namespace App\Enums;

/**
 * Professional verification is optional; advocates start "unverified".
 * Reviewing enrollment details (pending → verified) is a later Super Admin feature.
 */
enum AdvocateVerificationStatus: string
{
    case Unverified = 'unverified';
    case Pending = 'pending';
    case Verified = 'verified';
}

<?php

namespace App\Enums;

/** When a registered platform referral qualifies for its rewards (Phase 17 D13). */
enum ReferralQualificationRule: string
{
    /** The referee has a verified phone number and has created at least N cases. */
    case VerifiedPhoneAndCases = 'verified_phone_and_cases';
    /** The referee has made a first paid (non-test) payment. */
    case FirstPayment = 'first_payment';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

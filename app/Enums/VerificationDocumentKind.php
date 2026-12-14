<?php

namespace App\Enums;

/** What a verification document is (Phase 16, D6). */
enum VerificationDocumentKind: string
{
    case EnrollmentCertificate = 'enrollment_certificate';
    case BarIdCard = 'bar_id_card';
    case PracticeCertificate = 'practice_certificate';
    case Other = 'other';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

<?php

namespace App\Enums;

/** Who sees a plan (Phase 17 D2): everyone, invited advocates only (plan_invitations), or nobody (admin activation only). */
enum PlanVisibility: string
{
    case Public = 'public';
    case Invitation = 'invitation';
    case Hidden = 'hidden';

    /** @return array<int, string> */
    public static function values(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}

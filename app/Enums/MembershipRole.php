<?php

namespace App\Enums;

/**
 * A user's role inside one organization (separate from platform roles).
 * Chambers (Phase 08) use owner, senior_advocate, advocate, junior_advocate
 * and staff; admin is kept for law firms. Permissions per role:
 * config('legalworkspace.chambers.role_permissions') and ChamberPermissions.
 */
enum MembershipRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case SeniorAdvocate = 'senior_advocate';
    case Advocate = 'advocate';
    case JuniorAdvocate = 'junior_advocate';
    case Staff = 'staff';

    /** Roles a chamber can give to a member (the owner is the creator). @return array<int, self> */
    public static function assignable(): array
    {
        return [self::SeniorAdvocate, self::Advocate, self::JuniorAdvocate, self::Staff];
    }

    /** Owners and admins always hold every permission. */
    public function hasEverything(): bool
    {
        return $this === self::Owner || $this === self::Admin;
    }

    /** Listing order: owner first, then by seniority. */
    public function rank(): int
    {
        return match ($this) {
            self::Owner => 0,
            self::Admin => 1,
            self::SeniorAdvocate => 2,
            self::Advocate => 3,
            self::JuniorAdvocate => 4,
            self::Staff => 5,
        };
    }
}

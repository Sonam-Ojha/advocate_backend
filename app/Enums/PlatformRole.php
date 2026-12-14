<?php

namespace App\Enums;

/**
 * Platform-wide roles (Spatie permission roles, guard "web").
 * Keep in sync with frontend/src/features/auth/types.ts and app/src/features/auth/types.ts.
 */
enum PlatformRole: string
{
    case SuperAdmin = 'super_admin';
    case Advocate = 'advocate';
    case Client = 'client';

    /**
     * Baseline permissions granted to each role.
     *
     * @return array<int, string>
     */
    public function permissions(): array
    {
        return match ($this) {
            self::SuperAdmin => [Permission::AccessAdminPanel->value, Permission::ManageAi->value, Permission::ManageBilling->value, Permission::ManageCourts->value, Permission::ModerateCommunity->value],
            self::Advocate => [Permission::AccessAdvocatePortal->value, Permission::UseAiAssistant->value],
            self::Client => [Permission::AccessClientPortal->value],
        };
    }
}

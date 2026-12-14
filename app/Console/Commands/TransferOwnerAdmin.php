<?php

namespace App\Console\Commands;

use App\Enums\AdminStatus;
use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\AdminUsers;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Server-side recovery of the Owner Admin (Phase 16; SUPER_ADMIN_REQUIREMENTS §2.2.3): makes an existing, active admin the
 * Owner Admin when the current owner cannot do it from the console (lost access, left the organisation). The previous
 * owner stays a Super Admin. Never creates accounts; the transfer is written to the admin audit log.
 */
class TransferOwnerAdmin extends Command
{
    protected $signature = 'legalworkspace:transfer-owner
        {--email= : Email address of the admin who becomes the Owner Admin (asked when omitted)}
        {--reason= : Why ownership moves (asked when omitted)}';

    protected $description = 'Make an existing active admin the Owner Admin (previous owner stays a Super Admin)';

    public function handle(AdminAccess $access, AdminUsers $users): int
    {
        $email = Str::lower(trim((string) ($this->option('email') ?: $this->ask('Email address of the new Owner Admin'))));
        $user = $email === '' ? null : User::query()->where('email', $email)->first();
        $target = $user === null ? null : $access->rowOf($user);

        if ($user === null || $target === null || $target->status !== AdminStatus::Active || ! $user->isActive()) {
            $this->error('That email does not belong to an active admin. Nothing changed (this command never creates accounts or admins).');

            return self::FAILURE;
        }
        if ($target->isOwner()) {
            $this->info('This account is already the Owner Admin. Nothing changed.');

            return self::SUCCESS;
        }

        $reason = trim((string) ($this->option('reason') ?: $this->ask('Reason for the transfer')));
        if (mb_strlen($reason) < 3) {
            $this->error('A reason is required. Nothing changed.');

            return self::FAILURE;
        }
        $current = PlatformAdmin::query()->with('user')->where('owner_slot', 1)->first();
        $this->line('Current owner: '.($current?->user?->email ?? 'none').' → new owner: '.$email);
        if (! $this->confirm('Transfer ownership?', false)) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }

        $users->moveOwnership($current, $target, null, '[console] '.$reason);
        $this->info("{$email} is now the Owner Admin.");

        return self::SUCCESS;
    }
}

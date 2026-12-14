<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Admin\TwoFactor\TwoFactor;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Server-side two-factor recovery (Phase 19, D2): removes an admin's two-factor so they set it up again at their next console
 * sign-in — the Owner Admin's own recovery when no other way is left. Their website sessions end. Never creates accounts or
 * admins; the reset is written to the admin audit log with the reason.
 */
class ResetAdminTwoFactor extends Command
{
    protected $signature = 'legalworkspace:reset-admin-two-factor
        {email : Email address of the admin}
        {--reason= : Why two-factor is reset (asked when omitted)}
        {--force : Do not ask for confirmation}';

    protected $description = 'Reset the two-factor authentication of an admin (they set it up again at their next console sign-in)';

    public function handle(AdminAccess $access, TwoFactor $twoFactor): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $user = $email === '' ? null : User::query()->where('email', $email)->first();
        $admin = $user === null ? null : $access->rowOf($user);
        if ($admin === null) {
            $this->error('That email does not belong to an admin. Nothing changed (this command never creates accounts or admins).');

            return self::FAILURE;
        }
        if (! $admin->hasTwoFactor() && $admin->two_factor_secret === null) {
            $this->info('Two-factor is not set up for this admin. Nothing changed.');

            return self::SUCCESS;
        }
        $reason = trim((string) ($this->option('reason') ?: $this->ask('Reason for the reset')));
        if (mb_strlen($reason) < 3) {
            $this->error('A reason is required. Nothing changed.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm("Reset two-factor for {$email}? Their website sessions will end.", false)) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }
        $twoFactor->reset($admin->load('user'), null, '[console] '.$reason);
        $this->info("Two-factor was reset for {$email}. They set it up again at their next console sign-in.");

        return self::SUCCESS;
    }
}

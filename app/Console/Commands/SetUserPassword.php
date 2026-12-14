<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Sets (or replaces) the password of an EXISTING account, e.g. an account that
 * registered with mobile OTP and was later given Super Admin. It never creates
 * an account and changes nothing but the password: roles, permissions,
 * practices, email and phone stay as they are. The password is typed twice
 * with hidden input (never an option, so it stays out of shell history) and is
 * never printed or logged.
 */
class SetUserPassword extends Command
{
    protected $signature = 'legalworkspace:set-password
        {--email= : Email address of the existing account (asked when omitted)}';

    protected $description = 'Set the password of an existing account (never creates one; roles and data unchanged)';

    public function handle(): int
    {
        $email = Str::lower(trim((string) ($this->option('email') ?: $this->ask('Email address of the existing account'))));
        $user = $email === '' ? null : User::query()->where('email', $email)->first();

        if (! $user) {
            $this->error('No account uses that email address. Nothing changed (this command never creates accounts).');

            return self::FAILURE;
        }

        $roles = $user->getRoleNames()->implode(', ') ?: 'none';
        $this->line("Account: {$user->name} <{$email}> · roles: {$roles}");
        $this->line($user->hasPassword()
            ? 'This account already has a password; it will be replaced.'
            : 'This account has no password yet (mobile OTP only).');

        if (! $this->confirm('Set a new password for this account? Roles, permissions and data stay unchanged.', false)) {
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('New password (input hidden)', false);
        $confirmation = (string) $this->secret('Confirm new password', false);

        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            // Same rule as Super Admin passwords, in every environment.
            ['password' => ['required', 'confirmed', 'max:128', Password::min(12)->letters()->mixedCase()->numbers()->symbols()]],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            $this->warn('Nothing changed.');

            return self::FAILURE;
        }

        // Only the password column (hashed by the model cast) and a new remember token.
        $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();

        $this->info("Password set for {$email}. Roles and data were not changed.");

        return self::SUCCESS;
    }
}

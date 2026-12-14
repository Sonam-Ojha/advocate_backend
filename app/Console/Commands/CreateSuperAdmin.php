<?php

namespace App\Console\Commands;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

/**
 * Bootstraps a Super Admin account. Nothing is seeded: the password is typed
 * interactively (never passed as an option, so it stays out of shell history).
 */
class CreateSuperAdmin extends Command
{
    protected $signature = 'legalworkspace:create-super-admin
        {--name= : Full name}
        {--email= : Email address used to sign in}';

    protected $description = 'Create a Super Admin account (or promote an existing user by email)';

    public function handle(): int
    {
        if (! Role::query()->where('name', PlatformRole::SuperAdmin->value)->exists()) {
            $this->call('db:seed', ['--class' => RolesAndPermissionsSeeder::class, '--force' => true]);
        }

        $email = Str::lower(trim((string) ($this->option('email') ?: $this->ask('Email address'))));
        $existing = User::query()->where('email', $email)->first();

        if ($existing) {
            if (! $this->confirm("A user with {$email} exists. Grant Super Admin to this account?", false)) {
                $this->warn('Nothing changed.');

                return self::FAILURE;
            }
            $existing->assignRole(PlatformRole::SuperAdmin->value);
            $this->info("Super Admin granted to {$email}.");

            return self::SUCCESS;
        }

        $name = trim((string) ($this->option('name') ?: $this->ask('Full name')));
        $password = (string) $this->secret('Password (input hidden)');
        $confirmation = (string) $this->secret('Confirm password');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password, 'password_confirmation' => $confirmation],
            [
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'email' => ['required', 'email:rfc', 'max:191', 'unique:users,email'],
                // Super Admin passwords are always strong, in every environment.
                'password' => ['required', 'confirmed', 'max:128', Password::min(12)->letters()->mixedCase()->numbers()->symbols()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => $password,
            'preferred_locale' => config('app.locale'),
            'status' => UserStatus::Active,
        ])->save();
        $user->assignRole(PlatformRole::SuperAdmin->value);

        $this->info("Super Admin created: {$email}. Sign in at ".config('legalworkspace.frontend.app_url').'/admin/login');

        return self::SUCCESS;
    }
}

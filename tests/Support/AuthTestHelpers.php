<?php

namespace Tests\Support;

use App\Contracts\OtpSender;
use App\Enums\PlatformRole;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;

trait AuthTestHelpers
{
    protected FakeOtpSender $otpSender;

    /** Origin of the web SPA (listed in SANCTUM_STATEFUL_DOMAINS). */
    protected string $webOrigin = 'http://localhost:5173';

    protected function setUpAuth(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->otpSender = new FakeOtpSender;
        $this->app->instance(OtpSender::class, $this->otpSender);
        config([
            'sanctum.stateful' => ['localhost:5173'],
            'legalworkspace.auth.otp.expose_test_code' => false,
            'legalworkspace.auth.otp.resend_cooldown_seconds' => 60,
            'legalworkspace.auth.otp.max_per_hour' => 5,
            'legalworkspace.auth.otp.max_attempts' => 5,
        ]);
    }

    /** Sends the request as the web SPA (cookie session). */
    protected function fromWeb(): static
    {
        return $this->withHeaders(['Origin' => $this->webOrigin, 'Referer' => $this->webOrigin.'/']);
    }

    protected function makeUser(PlatformRole $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role->value);

        return $user;
    }

    protected function strongPassword(): string
    {
        // Generated per run; never a real credential.
        return 'Tst-'.bin2hex(random_bytes(6)).'-Aa9!';
    }
}

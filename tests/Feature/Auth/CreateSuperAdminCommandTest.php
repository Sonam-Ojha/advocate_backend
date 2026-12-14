<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateSuperAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_a_super_admin_with_a_prompted_password(): void
    {
        $password = 'Cmd-'.bin2hex(random_bytes(6)).'-Aa9!';

        $this->artisan('legalworkspace:create-super-admin', ['--name' => 'Platform Owner', '--email' => 'Owner@Example.test'])
            ->expectsQuestion('Password (input hidden)', $password)
            ->expectsQuestion('Confirm password', $password)
            ->assertSuccessful();

        $user = User::where('email', 'owner@example.test')->firstOrFail();
        $this->assertTrue($user->hasRole('super_admin'));
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_rejects_a_weak_password(): void
    {
        $this->artisan('legalworkspace:create-super-admin', ['--name' => 'Owner', '--email' => 'owner@example.test'])
            ->expectsQuestion('Password (input hidden)', 'weakpass')
            ->expectsQuestion('Confirm password', 'weakpass')
            ->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_promotes_an_existing_user_only_after_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'existing@example.test']);

        $this->artisan('legalworkspace:create-super-admin', ['--email' => 'existing@example.test'])
            ->expectsConfirmation('A user with existing@example.test exists. Grant Super Admin to this account?', 'no')
            ->assertFailed();
        $this->assertFalse($user->fresh()->hasRole('super_admin'));

        $this->artisan('legalworkspace:create-super-admin', ['--email' => 'existing@example.test'])
            ->expectsConfirmation('A user with existing@example.test exists. Grant Super Admin to this account?', 'yes')
            ->assertSuccessful();
        $this->assertTrue($user->fresh()->hasRole('super_admin'));
    }
}

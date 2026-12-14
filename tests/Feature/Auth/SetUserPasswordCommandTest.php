<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class SetUserPasswordCommandTest extends TestCase
{
    use AuthTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private const CONFIRM = 'Set a new password for this account? Roles, permissions and data stay unchanged.';

    public function test_sets_a_password_on_an_otp_only_account_and_keeps_roles_and_data(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'owner@example.test', 'password' => null, 'phone' => '+919000000099']);
        $user->assignRole(PlatformRole::SuperAdmin->value);
        $keep = ['name', 'email', 'phone', 'email_verified_at', 'phone_verified_at', 'status'];
        $before = array_intersect_key($user->fresh()->getAttributes(), array_flip($keep));
        $password = $this->strongPassword();

        $this->artisan('legalworkspace:set-password')
            ->expectsQuestion('Email address of the existing account', 'Owner@Example.test')
            ->expectsOutputToContain('no password yet')
            ->expectsConfirmation(self::CONFIRM, 'yes')
            ->expectsQuestion('New password (input hidden)', $password)
            ->expectsQuestion('Confirm new password', $password)
            ->doesntExpectOutputToContain($password)
            ->assertSuccessful();

        $fresh = $user->fresh();
        $this->assertTrue(Hash::check($password, $fresh->password));
        $this->assertSame(['advocate', 'super_admin'], $fresh->getRoleNames()->sort()->values()->all());
        $this->assertSame($before, array_intersect_key($fresh->getAttributes(), array_flip($keep)));
        $this->assertSame(1, User::count());

        // The admin sign-in now works with the new password.
        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'owner@example.test', 'password' => $password])->assertOk();
    }

    public function test_never_creates_an_account(): void
    {
        $this->artisan('legalworkspace:set-password', ['--email' => 'nobody@example.test'])->assertFailed();

        $this->assertSame(0, User::count());
    }

    public function test_weak_mismatched_or_declined_changes_nothing(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => null]);
        $password = $this->strongPassword();

        $this->artisan('legalworkspace:set-password', ['--email' => 'adv@example.test'])
            ->expectsConfirmation(self::CONFIRM, 'no')
            ->assertFailed();

        $this->artisan('legalworkspace:set-password', ['--email' => 'adv@example.test'])
            ->expectsConfirmation(self::CONFIRM, 'yes')
            ->expectsQuestion('New password (input hidden)', 'weakpass')
            ->expectsQuestion('Confirm new password', 'weakpass')
            ->assertFailed();

        $this->artisan('legalworkspace:set-password', ['--email' => 'adv@example.test'])
            ->expectsConfirmation(self::CONFIRM, 'yes')
            ->expectsQuestion('New password (input hidden)', $password)
            ->expectsQuestion('Confirm new password', $password.'x')
            ->assertFailed();

        $this->assertFalse($user->fresh()->hasPassword());
    }
}

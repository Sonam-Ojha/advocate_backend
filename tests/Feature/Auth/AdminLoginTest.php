<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class AdminLoginTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_super_admin_signs_in_from_the_web_panel(): void
    {
        $password = $this->strongPassword();
        $admin = $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'root@example.test', 'password' => $password]);

        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'root@example.test', 'password' => $password])
            ->assertOk()
            ->assertJsonPath('data.user.roles', ['super_admin'])
            ->assertJsonMissingPath('data.token');

        $this->assertAuthenticatedAs($admin, 'web');
    }

    public function test_super_admin_cannot_get_a_mobile_token(): void
    {
        $password = $this->strongPassword();
        $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'root@example.test', 'password' => $password]);

        $this->postJson('/api/v1/auth/admin/login', ['email' => 'root@example.test', 'password' => $password])
            ->assertForbidden()->assertJsonPath('code', 'admin_web_only');
    }

    public function test_non_admins_are_refused_with_the_generic_error(): void
    {
        $password = $this->strongPassword();
        $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $password]);

        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'adv@example.test', 'password' => $password])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertGuest('web');
    }

    public function test_admin_sign_in_is_strictly_rate_limited(): void
    {
        foreach (range(1, 3) as $ignored) {
            $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'root@example.test', 'password' => 'wrong-pass'])
                ->assertUnprocessable();
        }

        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'root@example.test', 'password' => 'wrong-pass'])
            ->assertStatus(429);
    }
}

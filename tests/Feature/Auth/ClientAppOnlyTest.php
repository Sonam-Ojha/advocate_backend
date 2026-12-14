<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use App\Models\AuthEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/**
 * Owner rule 2026-12-14 (KNOWN_ISSUES #198): clients sign in and register in the mobile app only. The website (cookie session) refuses
 * them with 403 `client_app_only`, and a client's existing website session ends on its next request; the app (token) is unchanged.
 */
class ClientAppOnlyTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_a_client_cannot_sign_in_with_a_password_on_the_website_but_can_in_the_app(): void
    {
        $password = $this->strongPassword();
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test', 'password' => $password]);

        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => 'asha@example.test', 'password' => $password])
            ->assertForbidden()
            ->assertJsonPath('code', 'client_app_only');
        $this->assertGuest('web');
        $this->assertNull($client->fresh()->last_login_at);
        $this->assertTrue(AuthEvent::query()->where('reason', 'client_app_only')->where('user_id', $client->id)->exists());

        $this->app['auth']->forgetGuards();
        $this->bearer($client);
        $this->postJson('/api/v1/auth/login', ['email' => 'asha@example.test', 'password' => $password, 'device_name' => 'Phone'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token']]);
    }

    public function test_a_client_cannot_sign_in_with_a_one_time_code_on_the_website(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);

        $this->fromWeb()->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $this->fromWeb()->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $this->otpSender->lastCodeFor('+919812345678')])
            ->assertForbidden()
            ->assertJsonPath('code', 'client_app_only');
        $this->assertGuest('web');
    }

    public function test_a_client_cannot_register_on_the_website_and_nothing_is_created(): void
    {
        $password = $this->strongPassword();

        $this->fromWeb()->postJson('/api/v1/auth/register/email', [
            'name' => 'Asha Rao', 'email' => 'asha@example.test', 'role' => 'client',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertForbidden()->assertJsonPath('code', 'client_app_only');

        $this->fromWeb()->postJson('/api/v1/auth/register/mobile', [
            'name' => 'Asha Rao', 'phone' => '9812345678', 'role' => 'client', 'code' => '123456',
        ])->assertForbidden()->assertJsonPath('code', 'client_app_only');

        $this->assertSame(0, User::query()->count());
        $this->assertGuest('web');
    }

    public function test_a_clients_existing_website_session_ends_on_the_next_request(): void
    {
        $client = $this->makeUser(PlatformRole::Client);
        $this->actingAs($client, 'web');

        $this->fromWeb()->getJson('/api/v1/auth/me')
            ->assertForbidden()
            ->assertJsonPath('code', 'client_app_only');
        $this->assertGuest('web');
    }

    public function test_advocates_keep_the_website_and_clients_keep_the_app(): void
    {
        $advocate = $this->makeUser(PlatformRole::Advocate)->fresh();
        $this->actingAs($advocate, 'web');
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.uuid', $advocate->uuid);

        $client = $this->makeUser(PlatformRole::Client)->fresh();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.uuid', $client->uuid);
    }
}

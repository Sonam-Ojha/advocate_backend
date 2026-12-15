<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class EmailAuthTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_advocate_registers_directly_without_verification_and_gets_a_token(): void
    {
        $password = $this->strongPassword();

        $response = $this->postJson('/api/v1/auth/register/email', [
            'name' => 'Asha Rao',
            'email' => '  Asha@Example.TEST ',
            'password' => $password,
            'password_confirmation' => $password,
            'role' => 'advocate',
            'locale' => 'hi',
            'device_name' => 'Pixel test',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.user.email', 'asha@example.test')
            ->assertJsonPath('data.user.roles', ['advocate'])
            ->assertJsonPath('data.user.locale', 'hi')
            ->assertJsonPath('data.user.advocate_profile.verification_status', 'unverified')
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonMissingPath('data.user.id');

        $this->assertStringContainsString('|'.config('sanctum.token_prefix'), $response->json('data.token'));
        $this->assertNotNull($response->json('data.expires_at'));

        $user = User::where('email', 'asha@example.test')->firstOrFail();
        $this->assertTrue($user->hasRole('advocate'));
        $this->assertSame(1, $user->organizations()->count(), 'advocate gets an individual practice');
        $this->assertSame('individual_practice', Organization::first()->type->value);
        $this->assertSame('Pixel test', $user->tokens()->first()->name);
    }

    public function test_a_client_cannot_self_register_without_an_invitation(): void
    {
        // Owner rule 2026-12-15: clients register only from their advocate's invitation, even with client sign-up switched on.
        config(['legalworkspace.auth.client_self_registration' => true]);
        $password = $this->strongPassword();

        $this->postJson('/api/v1/auth/register/email', [
            'name' => 'Ravi Kumar', 'email' => 'ravi@example.test', 'role' => 'client',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertForbidden()
            ->assertJsonPath('code', 'client_invitation_required');

        $this->assertSame(0, User::count());
        $this->assertSame(0, Organization::count());
    }

    public function test_web_registration_uses_a_session_cookie_and_returns_no_token(): void
    {
        $password = $this->strongPassword();

        $response = $this->fromWeb()->postJson('/api/v1/auth/register/email', [
            'name' => 'Web User', 'email' => 'web@example.test', 'role' => 'advocate',
            'password' => $password, 'password_confirmation' => $password,
        ]);

        $response->assertCreated()->assertJsonMissingPath('data.token');
        $this->assertAuthenticatedAs(User::where('email', 'web@example.test')->first(), 'web');
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.email', 'web@example.test');
    }

    public function test_registration_rejects_super_admin_role_and_bad_input(): void
    {
        $this->postJson('/api/v1/auth/register/email', [
            'name' => 'X', 'email' => 'not-an-email', 'role' => 'super_admin',
            'password' => 'short', 'password_confirmation' => 'different',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'email', 'role', 'password']);

        $this->assertSame(0, User::count());
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->makeUser(PlatformRole::Client, ['email' => 'taken@example.test']);
        $password = $this->strongPassword();

        $this->postJson('/api/v1/auth/register/email', [
            'name' => 'Someone', 'email' => 'TAKEN@example.test', 'role' => 'client',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_professional_details_are_required_only_when_verification_is_enabled(): void
    {
        config(['legalworkspace.auth.advocate_verification_required' => true]);
        $password = $this->strongPassword();
        $payload = [
            'name' => 'Advocate', 'email' => 'adv@example.test', 'role' => 'advocate',
            'password' => $password, 'password_confirmation' => $password,
        ];

        $this->postJson('/api/v1/auth/register/email', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['enrollment_number', 'bar_council']);

        $this->postJson('/api/v1/auth/register/email', $payload + [
            'enrollment_number' => 'D/1234/2020', 'bar_council' => 'Bar Council of Delhi',
        ])->assertCreated()->assertJsonPath('data.user.advocate_profile.enrollment_number', 'D/1234/2020');
    }

    public function test_advocate_self_registration_can_be_disabled(): void
    {
        config(['legalworkspace.auth.advocate_self_registration' => false]);
        $password = $this->strongPassword();

        $this->postJson('/api/v1/auth/register/email', [
            'name' => 'Advocate', 'email' => 'adv@example.test', 'role' => 'advocate',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertForbidden()->assertJsonPath('code', 'advocate_registration_disabled');
    }

    public function test_login_with_email_and_password_issues_a_token(): void
    {
        $password = $this->strongPassword();
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test', 'password' => $password]);

        $this->postJson('/api/v1/auth/login', ['email' => 'Client@Example.test', 'password' => $password])
            ->assertOk()
            ->assertJsonPath('data.user.uuid', $user->uuid)
            ->assertJsonStructure(['data' => ['token', 'expires_at']]);

        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_wrong_password_and_unknown_email_give_the_same_error(): void
    {
        $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test']);

        $wrong = $this->postJson('/api/v1/auth/login', ['email' => 'client@example.test', 'password' => 'wrong-password']);
        $unknown = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password']);

        $wrong->assertUnprocessable();
        $unknown->assertUnprocessable();
        $this->assertSame($wrong->json('errors.email'), $unknown->json('errors.email'));
    }

    public function test_otp_only_account_cannot_sign_in_with_a_password(): void
    {
        $this->makeUser(PlatformRole::Client, ['email' => 'otp@example.test', 'password' => null]);

        $this->postJson('/api/v1/auth/login', ['email' => 'otp@example.test', 'password' => ''])
            ->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => 'otp@example.test', 'password' => 'anything-at-all'])
            ->assertUnprocessable();
    }

    public function test_inactive_account_cannot_sign_in(): void
    {
        $password = $this->strongPassword();
        $this->makeUser(PlatformRole::Client, ['email' => 'off@example.test', 'password' => $password, 'status' => UserStatus::Suspended]);

        $this->postJson('/api/v1/auth/login', ['email' => 'off@example.test', 'password' => $password])
            ->assertForbidden()
            ->assertJsonPath('code', 'account_inactive');
    }

    public function test_super_admin_is_sent_to_the_admin_sign_in(): void
    {
        $password = $this->strongPassword();
        $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'root@example.test', 'password' => $password]);

        $this->postJson('/api/v1/auth/login', ['email' => 'root@example.test', 'password' => $password])
            ->assertForbidden()
            ->assertJsonPath('code', 'admin_sign_in_required');
    }

    public function test_login_is_rate_limited(): void
    {
        config(['legalworkspace.auth.login_attempts_per_minute' => 2]);

        foreach (range(1, 2) as $ignored) {
            $this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'nope-nope'])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'nope-nope'])->assertStatus(429);
    }

    public function test_email_method_can_be_disabled(): void
    {
        config(['legalworkspace.auth.email_password_enabled' => false]);

        $this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'whatever1'])
            ->assertForbidden()
            ->assertJsonPath('code', 'auth_method_disabled');
    }

    public function test_hindi_messages_are_returned_for_hindi_requests(): void
    {
        $this->withHeader('X-Locale', 'hi')
            ->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.test'])
            ->assertOk()
            ->assertJsonPath('message', trans('auth_api.reset_link_sent', [], 'hi'));
    }
}

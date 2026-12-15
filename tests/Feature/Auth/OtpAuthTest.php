<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\Organization;
use App\Models\OtpCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class OtpAuthTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_mobile_registration_with_otp(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '98765 43210', 'purpose' => 'register'])
            ->assertOk()
            ->assertJsonPath('data.phone', '+919876543210')
            ->assertJsonPath('data.expires_in', 600)
            ->assertJsonMissingPath('data.test_code');

        $code = $this->otpSender->lastCodeFor('+919876543210');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertNotSame($code, OtpCode::first()->code_hash, 'codes are stored hashed');

        $this->postJson('/api/v1/auth/register/mobile', [
            'phone' => '+91 98765-43210', 'code' => $code, 'name' => 'Meera Joshi', 'role' => 'advocate',
        ])->assertCreated()
            ->assertJsonPath('data.user.phone', '+919876543210')
            ->assertJsonPath('data.user.email', null)
            ->assertJsonPath('data.user.has_password', false)
            ->assertJsonPath('data.user.roles', ['advocate']);

        $this->assertNotNull(User::first()->phone_verified_at);
    }

    public function test_an_advocate_signs_up_with_the_mobile_number_only_and_completes_the_profile_afterwards(): void
    {
        // Owner rule 2026-12-15: Create account asks only for the number and the OTP, even when verification is required.
        config(['legalworkspace.auth.advocate_verification_required' => true]);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])->assertOk();

        $token = $this->postJson('/api/v1/auth/register/mobile', [
            'phone' => '9876543210', 'code' => $this->otpSender->lastCodeFor('+919876543210'), 'role' => 'advocate',
        ])->assertCreated()
            ->assertJsonPath('data.user.name', __('auth_api.default_advocate_name'))
            ->assertJsonPath('data.user.roles', ['advocate'])
            ->json('data.token');
        $user = User::query()->sole();
        $this->assertSame(__('auth_api.default_advocate_name'), Organization::query()->where('owner_id', $user->id)->sole()->name);

        // The profile step: name, optional email, then the professional details.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->patchJson('/api/v1/account/profile', ['name' => 'Meera Joshi', 'email' => 'meera@example.test'])
            ->assertOk()->assertJsonPath('data.name', 'Meera Joshi')->assertJsonPath('data.email', 'meera@example.test');
        $this->withToken($token)->patchJson('/api/v1/account/advocate-profile', ['enrollment_number' => 'D/123/2020', 'bar_council' => 'Bar Council of Delhi'])
            ->assertOk()->assertJsonPath('data.advocate_profile.enrollment_number', 'D/123/2020');
        // The practice named after the placeholder follows the real name.
        $this->assertSame('Meera Joshi', Organization::query()->where('owner_id', $user->id)->sole()->name);
    }

    public function test_a_client_mobile_registration_still_needs_a_name(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543211', 'purpose' => 'register'])->assertOk();
        $this->postJson('/api/v1/auth/register/mobile', [
            'phone' => '9876543211', 'code' => $this->otpSender->lastCodeFor('+919876543211'), 'role' => 'client',
        ])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_mobile_registration_rejects_a_wrong_code_and_registered_numbers(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])->assertOk();

        $this->postJson('/api/v1/auth/register/mobile', [
            'phone' => '9876543210', 'code' => '000000', 'name' => 'Wrong Code', 'role' => 'advocate',
        ])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame(0, User::count());

        $this->makeUser(PlatformRole::Client, ['phone' => '+919999999999']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9999999999', 'purpose' => 'register'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_login_with_otp_issues_a_token_and_web_gets_a_session(): void
    {
        // An advocate: clients get no website session (ClientAppOnlyTest).
        $user = $this->makeUser(PlatformRole::Advocate, ['phone' => '+919812345678', 'phone_verified_at' => null]);

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $this->otpSender->lastCodeFor('+919812345678')])
            ->assertOk()
            ->assertJsonPath('data.user.uuid', $user->uuid)
            ->assertJsonStructure(['data' => ['token']]);
        $this->assertNotNull($user->fresh()->phone_verified_at);

        $this->travel(2)->minutes();
        $this->fromWeb()->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $this->fromWeb()->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $this->otpSender->lastCodeFor('+919812345678')])
            ->assertOk()
            ->assertJsonMissingPath('data.token');
        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_login_otp_does_not_reveal_whether_a_number_is_registered(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);

        $known = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);
        $unknown = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9800000000', 'purpose' => 'login']);

        $known->assertOk();
        $unknown->assertOk();
        $this->assertSame($known->json('message'), $unknown->json('message'));
        $this->assertSame(array_keys($known->json('data')), array_keys($unknown->json('data')));
        $this->assertNull($this->otpSender->lastCodeFor('+919800000000'), 'nothing is sent to unknown numbers');
        $this->assertNotNull($this->otpSender->lastCodeFor('+919812345678'));
    }

    public function test_suspended_users_and_super_admins_receive_no_login_code(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919811111111', 'status' => UserStatus::Suspended]);
        $this->makeUser(PlatformRole::SuperAdmin, ['phone' => '+919822222222']);

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9811111111', 'purpose' => 'login'])->assertOk();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9822222222', 'purpose' => 'login'])->assertOk();

        $this->assertSame([], $this->otpSender->sent);
    }

    public function test_resend_cooldown_and_hourly_limit(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])->assertOk();

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'otp_throttled')
            ->assertHeader('Retry-After');

        foreach (range(2, 5) as $ignored) {
            $this->travel(61)->seconds();
            $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])->assertOk();
        }

        // Sixth code within the hour: refused until the first code (305 s ago) leaves the window.
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])
            ->assertStatus(429)->assertHeader('Retry-After', (string) (3600 - 5 * 61));

        $this->travel(3600 - 5 * 61 - 1)->seconds();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])
            ->assertStatus(429)->assertHeader('Retry-After', '1');

        $this->travel(1)->seconds();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])->assertOk();
    }

    public function test_new_code_replaces_the_old_one(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);
        $first = $this->otpSender->lastCodeFor('+919812345678');
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);
        $second = $this->otpSender->lastCodeFor('+919812345678');

        if ($first !== $second) {
            $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $first])->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $second])->assertOk();
    }

    public function test_code_expires_and_cannot_be_reused(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);
        $code = $this->otpSender->lastCodeFor('+919812345678');

        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertUnprocessable();

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);
        $code = $this->otpSender->lastCodeFor('+919812345678');
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertOk();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertUnprocessable();
    }

    public function test_code_is_invalidated_after_too_many_wrong_attempts(): void
    {
        config(['legalworkspace.auth.otp.max_attempts' => 3]);
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);
        $code = $this->otpSender->lastCodeFor('+919812345678');
        $wrong = $code === '111111' ? '222222' : '111111';

        foreach (range(1, 3) as $ignored) {
            $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $wrong])->assertUnprocessable();
        }

        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertUnprocessable();
    }

    public function test_test_code_is_exposed_only_by_the_dev_adapter_when_enabled(): void
    {
        config(['legalworkspace.auth.otp.expose_test_code' => true]);

        $response = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])->assertOk();
        $this->assertSame($this->otpSender->lastCodeFor('+919876543210'), $response->json('data.test_code'));

        $this->app->detectEnvironment(fn () => 'production');
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'register'])
            ->assertOk()->assertJsonMissingPath('data.test_code');
    }

    public function test_invalid_phone_numbers_are_rejected(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => 'abc', 'purpose' => 'login'])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'reset'])
            ->assertUnprocessable()->assertJsonValidationErrors('purpose');
    }

    public function test_otp_method_can_be_disabled(): void
    {
        config(['legalworkspace.auth.mobile_otp_enabled' => false]);

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9876543210', 'purpose' => 'login'])
            ->assertForbidden()->assertJsonPath('code', 'auth_method_disabled');
    }
}

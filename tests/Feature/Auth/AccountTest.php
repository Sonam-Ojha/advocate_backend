<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function bearer(User $user, string $device = 'phone'): array
    {
        // The test app keeps the resolved user between requests; reset it so
        // every request authenticates from its own token.
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken($device, ['*'], now()->addDay())->plainTextToken];
    }

    public function test_protected_endpoints_require_authentication(): void
    {
        $this->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
        $this->patchJson('/api/v1/account/profile', ['name' => 'X'])->assertUnauthorized();
        $this->getJson('/api/v1/account/devices')->assertUnauthorized();
    }

    public function test_me_returns_roles_and_permissions_without_internal_id(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate);

        $this->withHeaders($this->bearer($user))->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.uuid', $user->uuid)
            ->assertJsonPath('data.roles', ['advocate'])
            ->assertJsonPath('data.permissions', ['portal.advocate.access', 'ai.assistant.use'])
            ->assertJsonMissingPath('data.id')
            ->assertJsonMissingPath('data.password');
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $token = $user->createToken('old', ['*'], now()->subMinute())->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_suspended_user_is_signed_out_on_next_request(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $headers = $this->bearer($user);
        $user->forceFill(['status' => UserStatus::Suspended])->save();

        $this->withHeaders($headers)->getJson('/api/v1/auth/me')
            ->assertForbidden()->assertJsonPath('code', 'account_inactive');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $current = $this->bearer($user, 'this phone');
        $this->bearer($user, 'tablet');

        $this->withHeaders($current)->postJson('/api/v1/auth/logout')->assertOk();

        $this->assertSame(['tablet'], $user->tokens()->pluck('name')->all());
    }

    public function test_logout_all_revokes_every_token(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $headers = $this->bearer($user);
        $this->bearer($user, 'tablet');

        $this->withHeaders($headers)->postJson('/api/v1/auth/logout-all')->assertOk();

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_web_logout_ends_the_session(): void
    {
        $password = $this->strongPassword();
        $this->makeUser(PlatformRole::Advocate, ['email' => 'web@example.test', 'password' => $password]);

        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => 'web@example.test', 'password' => $password])->assertOk();
        $this->assertAuthenticated('web');

        $this->fromWeb()->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertGuest('web');
    }

    public function test_profile_update_changes_name_locale_and_resets_email_verification(): void
    {
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'old@example.test']);

        $this->withHeaders($this->bearer($user))->patchJson('/api/v1/account/profile', [
            'name' => 'New Name', 'email' => 'New@Example.test', 'locale' => 'hi',
        ])->assertOk()
            ->assertJsonPath('data.name', 'New Name')
            ->assertJsonPath('data.email', 'new@example.test')
            ->assertJsonPath('data.email_verified_at', null)
            ->assertJsonPath('data.locale', 'hi');
    }

    public function test_profile_rejects_unsupported_locale_and_taken_email(): void
    {
        $this->makeUser(PlatformRole::Client, ['email' => 'taken@example.test']);
        $user = $this->makeUser(PlatformRole::Client);

        $this->withHeaders($this->bearer($user))->patchJson('/api/v1/account/profile', [
            'email' => 'taken@example.test', 'locale' => 'fr',
        ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'locale']);
    }

    public function test_email_cannot_be_removed_from_an_account_without_a_phone(): void
    {
        $user = $this->makeUser(PlatformRole::Client, ['phone' => null]);

        $this->withHeaders($this->bearer($user))->patchJson('/api/v1/account/profile', ['email' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_password_change_requires_the_current_password_and_signs_out_other_devices(): void
    {
        $old = $this->strongPassword();
        $user = $this->makeUser(PlatformRole::Client, ['password' => $old]);
        $headers = $this->bearer($user, 'this phone');
        $this->bearer($user, 'tablet');
        $new = $this->strongPassword();

        $this->withHeaders($headers)->putJson('/api/v1/account/password', [
            'current_password' => 'wrong-password', 'password' => $new, 'password_confirmation' => $new,
        ])->assertUnprocessable()->assertJsonValidationErrors('current_password');

        $this->withHeaders($headers)->putJson('/api/v1/account/password', [
            'current_password' => $old, 'password' => $new, 'password_confirmation' => $new,
        ])->assertOk();

        $this->assertTrue(Hash::check($new, $user->fresh()->password));
        $this->assertSame(['this phone'], $user->tokens()->pluck('name')->all());
    }

    public function test_password_change_keeps_this_browser_signed_in_and_ends_other_browser_sessions(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'web@example.test', 'password' => $this->strongPassword()]);
        $user->forceFill(['password' => $old = $this->strongPassword()])->save();
        // What Sanctum's AuthenticateSession stored in every browser session signed in before the change.
        $staleHash = $this->app['auth']->guard('web')->hashPasswordForCookie($user->getAuthPassword());
        $new = $this->strongPassword();

        // This browser changes the password and stays signed in.
        $this->actingAs($user->fresh(), 'web')->fromWeb()->withSession(['password_hash_web' => $staleHash])
            ->putJson('/api/v1/account/password', ['current_password' => $old, 'password' => $new, 'password_confirmation' => $new])
            ->assertOk();
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk();

        // Another browser still carries the old password's hash: it is signed out.
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh(), 'web')->fromWeb()->withSession(['password_hash_web' => $staleHash])
            ->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_otp_only_user_can_set_a_first_password_once_an_email_exists(): void
    {
        $user = $this->makeUser(PlatformRole::Client, ['email' => null, 'password' => null]);
        $headers = $this->bearer($user);
        $new = $this->strongPassword();

        $this->withHeaders($headers)->putJson('/api/v1/account/password', ['password' => $new, 'password_confirmation' => $new])
            ->assertUnprocessable()->assertJsonValidationErrors('password');

        $user->forceFill(['email' => 'otp@example.test'])->save();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers)->putJson('/api/v1/account/password', ['password' => $new, 'password_confirmation' => $new])
            ->assertOk()->assertJsonPath('data.has_password', true);
    }

    public function test_advocate_profile_is_only_for_advocates(): void
    {
        $advocate = $this->makeUser(PlatformRole::Advocate);
        $client = $this->makeUser(PlatformRole::Client);
        $payload = ['enrollment_number' => 'MH/123/2019', 'bar_council' => 'Bar Council of Maharashtra and Goa'];

        $this->withHeaders($this->bearer($advocate))->patchJson('/api/v1/account/advocate-profile', $payload)
            ->assertOk()
            ->assertJsonPath('data.advocate_profile.enrollment_number', 'MH/123/2019')
            ->assertJsonPath('data.advocate_profile.verification_status', 'unverified');

        $this->withHeaders($this->bearer($client))->patchJson('/api/v1/account/advocate-profile', $payload)
            ->assertForbidden();
    }

    public function test_devices_list_and_revoke(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $other = $this->makeUser(PlatformRole::Client);
        $headers = $this->bearer($user, 'this phone');
        $this->bearer($user, 'tablet');
        $foreign = $other->createToken('theirs')->accessToken;

        $devices = $this->withHeaders($headers)->getJson('/api/v1/account/devices')->assertOk()->json('data');
        $this->assertCount(2, $devices);
        $tablet = collect($devices)->firstWhere('name', 'tablet');
        $this->assertFalse($tablet['current']);
        $this->assertTrue(collect($devices)->firstWhere('name', 'this phone')['current']);

        $this->withHeaders($headers)->deleteJson('/api/v1/account/devices/'.$foreign->id)->assertNotFound();
        $this->withHeaders($headers)->deleteJson('/api/v1/account/devices/'.$tablet['id'])->assertOk();
        $this->assertSame(['this phone'], $user->tokens()->pluck('name')->all());
        $this->assertSame(1, $other->tokens()->count());
    }
}

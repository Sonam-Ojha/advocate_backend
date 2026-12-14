<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Notification::fake();
    }

    public function test_forgot_password_sends_a_link_to_the_web_app_without_revealing_accounts(): void
    {
        // An advocate on the website gets the link; clients and the app get a code (PasswordResetCodeTest).
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'client@example.test']);

        $known = $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'Client@example.test'])->assertOk();
        $unknown = $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.test'])->assertOk();
        $this->assertSame($known->json('message'), $unknown->json('message'));

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, config('legalworkspace.frontend.app_url').'/reset-password?token=')
                && str_contains($url, 'email='.urlencode('client@example.test'));
        });
        Notification::assertCount(1);
    }

    public function test_reset_sets_the_password_and_revokes_all_tokens(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'client@example.test']);
        $user->createToken('phone');
        $token = null;

        $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'client@example.test']);
        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $password = $this->strongPassword();
        $this->postJson('/api/v1/auth/password/reset', [
            'token' => $token, 'email' => 'client@example.test',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertOk();

        $this->assertTrue(Hash::check($password, $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());

        // The token is single use.
        $this->postJson('/api/v1/auth/password/reset', [
            'token' => $token, 'email' => 'client@example.test',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_reset_rejects_an_invalid_token(): void
    {
        $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test']);
        $password = $this->strongPassword();

        $this->postJson('/api/v1/auth/password/reset', [
            'token' => 'not-a-real-token', 'email' => 'client@example.test',
            'password' => $password, 'password_confirmation' => $password,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Enums\PlatformRole;
use App\Models\PasswordResetCode;
use App\Models\User;
use App\Notifications\Account\PasswordChangedNotification;
use App\Notifications\Account\PasswordResetCodeMail;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

/**
 * Password reset with a code entered in the app (#198): clients never get a link to the website; anyone asking from the app gets a
 * code; advocates and Super Admins on the website keep the link (PasswordResetTest).
 */
class PasswordResetCodeTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Notification::fake();
        config(['mail.default' => 'smtp']); // a mailer that delivers (faked here), so the code is mailed
    }

    /** The code from the faked mail sent to this address. */
    private function mailedCode(string $email): string
    {
        $code = null;
        Notification::assertSentOnDemand(PasswordResetCodeMail::class, function (PasswordResetCodeMail $mail, array $channels, AnonymousNotifiable $to) use ($email, &$code) {
            if (($to->routes['mail'] ?? null) !== $email) {
                return false;
            }
            $code = $mail->toMail($to)->introLines[1];

            return true;
        });

        return (string) $code;
    }

    private function reset(string $email, string $code, ?string $password = null): TestResponse
    {
        $password ??= $this->strongPassword();
        $this->travel(61)->seconds(); // the auth-password limit is 5 a minute per IP (also caps guessing codes)

        return $this->postJson('/api/v1/auth/password/reset', [
            'email' => $email, 'code' => $code, 'password' => $password, 'password_confirmation' => $password,
        ]);
    }

    public function test_a_client_gets_a_code_from_the_app_and_the_website_never_a_link(): void
    {
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test']);

        $known = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'Asha@example.test'])->assertOk();
        $unknown = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.test'])->assertOk();
        $this->assertSame($known->json('message'), $unknown->json('message'));
        $this->assertNull($known->json('data'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', $this->mailedCode('asha@example.test'));

        $this->travel(2)->minutes();
        $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk();

        Notification::assertNotSentTo($client, ResetPassword::class);
        Notification::assertSentOnDemandTimes(PasswordResetCodeMail::class, 2);
    }

    public function test_an_advocate_in_the_app_gets_a_code_and_a_super_admin_always_the_link(): void
    {
        $this->makeUser(PlatformRole::Advocate, ['email' => 'meera@example.test']);
        $admin = $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'admin@example.test']);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'meera@example.test'])->assertOk();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'admin@example.test'])->assertOk();

        $this->assertNotSame('', $this->mailedCode('meera@example.test'));
        Notification::assertSentTo($admin, ResetPassword::class);
        Notification::assertSentOnDemandTimes(PasswordResetCodeMail::class, 1);
    }

    public function test_the_code_sets_the_new_password_once_and_signs_out_everywhere(): void
    {
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test']);
        $client->createToken('old phone');
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk();
        $code = $this->mailedCode('asha@example.test');

        $password = $this->strongPassword();
        $this->reset('asha@example.test', $code, $password)->assertOk();

        $this->assertTrue(Hash::check($password, $client->fresh()->password));
        $this->assertSame(0, $client->tokens()->count());
        Notification::assertSentTo($client, PasswordChangedNotification::class);

        $this->reset('asha@example.test', $code)->assertUnprocessable()->assertJsonValidationErrors('code');
    }

    public function test_wrong_expired_and_unknown_codes_are_refused_alike_and_attempts_are_limited(): void
    {
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test']);
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk();
        $code = $this->mailedCode('asha@example.test');
        $wrong = $code === '000000' ? '111111' : '000000';
        $before = $client->fresh()->password;

        // One answer for every refusal (unknown email, wrong, expired, used code, too many attempts): no hint whether the account exists.
        $unknown = $this->reset('nobody@example.test', $code)->assertUnprocessable()->json('errors.code.0');
        $this->assertSame(__('auth_api.reset_code_invalid'), $unknown);
        for ($i = 0; $i < 5; $i++) {
            $this->reset('asha@example.test', $wrong)->assertUnprocessable()->assertJsonPath('errors.code.0', $unknown);
        }
        $this->assertSame(5, PasswordResetCode::query()->value('attempts'));
        $this->reset('asha@example.test', $code)->assertUnprocessable()->assertJsonPath('errors.code.0', $unknown);
        $this->assertSame(5, PasswordResetCode::query()->value('attempts'));
        $this->assertSame($before, $client->fresh()->password);

        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk();
        $fresh = PasswordResetCode::query()->latest('id')->first();
        $this->travel(10)->minutes();
        $this->assertTrue($fresh->expires_at->isPast());
        $this->reset('asha@example.test', '123456')->assertUnprocessable()->assertJsonPath('errors.code.0', $unknown);
        $this->assertSame($before, $client->fresh()->password);
    }

    public function test_a_new_code_replaces_the_old_one_and_requests_are_throttled(): void
    {
        $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test']);
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk();
        $first = $this->mailedCode('asha@example.test');

        // Within the cooldown nothing new is sent, with the same answer as for an unknown email.
        $known = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk()->json();
        $unknown = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.test'])->assertOk()->json();
        $this->assertSame($unknown, $known);
        $this->assertSame(1, PasswordResetCode::query()->count());

        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk();
        $this->assertSame(1, PasswordResetCode::query()->whereNull('consumed_at')->where('expires_at', '>', now())->count());
        if (PasswordResetCode::query()->count() === 2) {
            $this->reset('asha@example.test', $first)->assertUnprocessable();
        }
    }

    public function test_with_the_log_mailer_nothing_is_mailed_and_the_code_is_shown_only_in_test_mode(): void
    {
        config(['mail.default' => 'log']);
        $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test']);

        $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk()->assertJsonMissingPath('data.test_code');
        Notification::assertNothingSent();

        $this->travel(2)->minutes();
        config(['legalworkspace.auth.otp.expose_test_code' => true]);
        $code = $this->postJson('/api/v1/auth/password/forgot', ['email' => 'asha@example.test'])->assertOk()->json('data.test_code');
        $this->reset('asha@example.test', (string) $code)->assertOk();
        Notification::assertSentOnDemandTimes(PasswordResetCodeMail::class, 0);
    }

    public function test_a_website_reset_link_is_refused_for_a_client(): void
    {
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'asha@example.test']);
        $before = $client->password;
        $token = Password::createToken($client);
        $password = $this->strongPassword();

        $this->fromWeb()->postJson('/api/v1/auth/password/reset', [
            'email' => 'asha@example.test', 'token' => $token, 'password' => $password, 'password_confirmation' => $password,
        ])->assertForbidden()->assertJsonPath('code', 'client_app_only');

        $this->assertSame($before, $client->fresh()->password);
        $this->assertSame(1, User::query()->count());
    }
}

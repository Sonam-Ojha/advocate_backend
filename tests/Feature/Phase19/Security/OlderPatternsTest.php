<?php

namespace Tests\Feature\Phase19\Security;

use App\Enums\PlatformRole;
use App\Models\EmailVerificationCode;
use App\Services\Account\EmailVerification;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (D12, KNOWN_ISSUES #199): the reset link and email verification follow the #198 reset-code pattern. */
class OlderPatternsTest extends TestCase
{
    use AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    public function test_a_throttled_reset_link_request_answers_like_any_other_and_sends_nothing(): void
    {
        Notification::fake();
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test']);

        $first = $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'adv@example.test'])->assertOk();
        $second = $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'adv@example.test'])->assertOk();
        $unknown = $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'nobody@example.test'])->assertOk();

        $this->assertSame($first->json(), $second->json());
        $this->assertSame($first->json(), $unknown->json());
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
    }

    public function test_a_mail_failure_is_reported_not_returned(): void
    {
        Exceptions::fake();
        $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test']);
        Password::shouldReceive('sendResetLink')->once()->andThrow(new RuntimeException('Connection to mail server refused'));

        $response = $this->fromWeb()->postJson('/api/v1/auth/password/forgot', ['email' => 'adv@example.test'])->assertOk();
        $this->assertStringNotContainsString('mail server', (string) $response->getContent());
        Exceptions::assertReported(RuntimeException::class);
    }

    public function test_email_verification_counts_the_attempt_before_comparing(): void
    {
        config(['legalworkspace.auth.otp.expose_test_code' => true, 'legalworkspace.auth.otp.max_attempts' => 3]);
        $user = $this->practiceOwner(['email' => 'arun@example.com', 'email_verified_at' => null]);
        $service = app(EmailVerification::class);
        $code = $service->send($user)['test_code'];
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 2) as $ignored) {
            try {
                $service->verify($user, $wrong);
                $this->fail('a wrong code passed');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(2, EmailVerificationCode::query()->value('attempts'));
        // The third attempt is counted too and may still pass; a fourth never reaches the comparison.
        $service->verify($user->fresh(), $code);
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(3, EmailVerificationCode::query()->value('attempts'));

        $other = $this->practiceOwner(['email' => 'meera@example.com', 'email_verified_at' => null]);
        $code = $service->send($other)['test_code'];
        EmailVerificationCode::query()->where('user_id', $other->id)->update(['attempts' => 3]);
        try {
            $service->verify($other, $code);
            $this->fail('the limit was passed');
        } catch (ValidationException $e) {
            $this->assertSame([__('auth_api.email_code_attempts')], $e->errors()['code']);
        }
        $this->assertNull($other->fresh()->email_verified_at);
    }
}

<?php

namespace Tests\Feature\Auth;

use App\Contracts\OtpSender;
use App\Enums\OtpPurpose;
use App\Enums\PlatformRole;
use App\Enums\SmsDeliveryStatus;
use App\Models\SmsDelivery;
use App\Services\Otp\LogOtpSender;
use App\Services\Otp\OtpDeliveryException;
use App\Services\Otp\OtpDeliveryResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

/**
 * The development OTP adapter (AUTH_OTP_DRIVER=log), used for real here
 * instead of FakeOtpSender: it must never write the code anywhere, local
 * sign-in must keep working through the on-screen test code, and nothing of
 * it may work in production.
 */
class LogOtpSenderTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->app->instance(OtpSender::class, new LogOtpSender);
        config(['legalworkspace.auth.otp.expose_test_code' => true]);
    }

    /** Everything the adapter passed to the logger, as one string. */
    private function loggedText(): string
    {
        $text = '';
        Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context = []) use (&$text) {
            $text .= $message.json_encode($context, JSON_UNESCAPED_UNICODE);

            return true;
        });

        return $text;
    }

    public function test_the_log_holds_neither_the_code_nor_the_phone_number(): void
    {
        Log::spy();

        (new LogOtpSender)->send('+919812345678', '482913', OtpPurpose::Login, 'hi');

        $logged = $this->loggedText();
        $this->assertStringContainsString('[OTP test adapter]', $logged);
        $this->assertStringNotContainsString('482913', $logged);
        $this->assertStringNotContainsString('9812345678', $logged);
        $this->assertStringContainsString('5678', $logged, 'only the last four digits, to tell numbers apart');
    }

    public function test_local_otp_sign_in_works_with_the_on_screen_code_and_logs_no_code(): void
    {
        Log::spy();
        $user = $this->makeUser(PlatformRole::Advocate, ['phone' => '+919812345678']);

        $code = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])
            ->assertOk()
            ->json('data.test_code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.uuid', $user->uuid);

        $this->assertStringNotContainsString($code, $this->loggedText());
        $this->assertSame(SmsDeliveryStatus::Logged, SmsDelivery::first()->status);
    }

    public function test_codes_are_never_shown_outside_local_and_testing(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->app->detectEnvironment(fn () => 'staging');

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])
            ->assertOk()
            ->assertJsonMissingPath('data.test_code');
    }

    public function test_production_refuses_the_adapter_even_when_code_display_is_switched_on(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        try {
            (new LogOtpSender)->send('+919812345678', '482913', OtpPurpose::Register, 'en');
            $this->fail('The log adapter must refuse to run in production.');
        } catch (OtpDeliveryException $e) {
            $this->assertSame('log_driver_in_production', $e->errorCode);
        }

        $response = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'register']);
        $response->assertStatus(500)->assertJsonMissingPath('data.test_code');
        $this->assertDoesNotMatchRegularExpression('/\b\d{6}\b/', (string) $response->getContent(), 'no code in the error either');

        $failed = SmsDelivery::first();
        $this->assertSame(SmsDeliveryStatus::Failed, $failed->status);
        $this->assertSame('log_driver_in_production', $failed->error_code);
    }

    public function test_demo_numbers_sign_in_with_the_on_screen_code_in_production_and_no_other_number_does(): void
    {
        config([
            'legalworkspace.auth.otp.expose_test_code' => false,
            'legalworkspace.auth.otp.demo_phones' => ['+919812345678'],
            'legalworkspace.auth.mobile_otp_enabled' => true,
        ]);
        $demo = $this->makeUser(PlatformRole::Advocate, ['phone' => '+919812345678']);
        $this->makeUser(PlatformRole::Advocate, ['phone' => '+919812345679']);
        $this->app->detectEnvironment(fn () => 'production');

        $code = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])
            ->assertOk()
            ->json('data.test_code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])
            ->assertOk()
            ->assertJsonPath('data.user.uuid', $demo->uuid);

        $other = $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345679', 'purpose' => 'login']);
        $other->assertStatus(500)->assertJsonMissingPath('data.test_code');
        $this->assertDoesNotMatchRegularExpression('/\b\d{6}\b/', (string) $other->getContent());

        // Unknown number: the same answer as always, without a code.
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345670', 'purpose' => 'login'])
            ->assertOk()->assertJsonMissingPath('data.test_code');
    }

    public function test_a_demo_number_never_opens_a_super_admin_account(): void
    {
        config([
            'legalworkspace.auth.otp.expose_test_code' => false,
            'legalworkspace.auth.otp.demo_phones' => ['+919812345678'],
            'legalworkspace.auth.mobile_otp_enabled' => true,
        ]);
        $this->makeUser(PlatformRole::SuperAdmin, ['phone' => '+919812345678']);
        $this->app->detectEnvironment(fn () => 'production');

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])
            ->assertOk()->assertJsonPath('data.test_code', null);
    }

    public function test_demo_numbers_get_no_on_screen_code_once_a_real_provider_is_set(): void
    {
        config([
            'legalworkspace.auth.otp.expose_test_code' => false,
            'legalworkspace.auth.otp.demo_phones' => ['+919812345679'],
            'legalworkspace.auth.mobile_otp_enabled' => true,
        ]);
        $this->makeUser(PlatformRole::Advocate, ['phone' => '+919812345679']);
        $this->app->detectEnvironment(fn () => 'production');

        $provider = new class implements OtpSender
        {
            public function send(string $phone, string $code, OtpPurpose $purpose, string $locale): OtpDeliveryResult
            {
                return new OtpDeliveryResult('provider', SmsDeliveryStatus::Logged);
            }

            public function isTestAdapter(): bool
            {
                return false;
            }
        };
        $this->app->instance(OtpSender::class, $provider);

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345679', 'purpose' => 'login'])
            ->assertOk()->assertJsonMissingPath('data.test_code');
    }
}

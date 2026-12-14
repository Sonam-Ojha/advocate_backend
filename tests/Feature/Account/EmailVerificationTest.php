<?php

namespace Tests\Feature\Account;

use App\Models\EmailVerificationCode;
use App\Notifications\Account\EmailVerificationCodeMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\AuthTestHelpers;
use Tests\Support\ChamberTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 09: proving email ownership, and the chamber invitation fix that depends on it. */
class EmailVerificationTest extends TestCase
{
    use AuthTestHelpers, ChamberTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function send(array $headers): TestResponse
    {
        return $this->withHeaders($headers)->postJson('/api/v1/account/email/verification');
    }

    public function test_code_flow_with_test_codes_only_where_allowed(): void
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $user = $this->practiceOwner(['email' => 'Priya@Example.com', 'email_verified_at' => null]);
        $headers = $this->bearer($user);

        // The array/log mailer never carries the code; without the flag it is not returned either.
        $this->send($headers)->assertOk()->assertJsonPath('data.delivery', 'pending_provider')->assertJsonMissingPath('data.test_code');
        $this->send($headers)->assertStatus(429)->assertJsonPath('code', 'email_code_cooldown');

        config(['legalworkspace.auth.otp.expose_test_code' => true]);
        Carbon::setTestNow('2026-12-09 10:01:01');
        $code = $this->send($headers)->assertOk()->json('data.test_code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertNotSame($code, EmailVerificationCode::query()->latest('id')->value('code_hash'));

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $wrong])
            ->assertUnprocessable()->assertJsonValidationErrors(['code']);
        $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $code])
            ->assertOk()->assertJsonPath('data.user.email', 'Priya@Example.com');
        $this->assertNotNull($user->refresh()->email_verified_at);
        $this->send($headers)->assertUnprocessable()->assertJsonPath('code', 'email_already_verified');

        // Changing the email clears verification again.
        $this->withHeaders($headers)->patchJson('/api/v1/account/profile', ['email' => 'priya.new@example.com'])->assertOk();
        $this->assertNull($user->refresh()->email_verified_at);
    }

    public function test_attempts_expiry_hourly_limit_and_real_mail(): void
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        config(['legalworkspace.auth.otp.expose_test_code' => true]);
        $user = $this->practiceOwner(['email' => 'arun@example.com', 'email_verified_at' => null]);
        $headers = $this->bearer($user);

        $code = $this->send($headers)->json('data.test_code');
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $wrong])->assertUnprocessable();
        }
        Carbon::setTestNow('2026-12-09 10:01:01'); // next throttle window; the code stays locked
        $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $code])->assertUnprocessable();

        $code = $this->send($headers)->json('data.test_code');
        Carbon::setTestNow('2026-12-09 10:20:00'); // past the 10-minute TTL
        $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $code])->assertUnprocessable();

        for ($minute = 21; $minute <= 23; $minute++) {
            Carbon::setTestNow("2026-12-09 10:{$minute}:30");
            $this->send($headers)->assertOk();
        }
        Carbon::setTestNow('2026-12-09 10:30:00');
        $this->send($headers)->assertStatus(429)->assertJsonPath('code', 'email_code_limit');

        // A real mailer sends the code by email and never returns it.
        Notification::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.transport' => 'smtp']);
        Carbon::setTestNow('2026-12-09 11:31:00');
        $this->send($headers)->assertOk()->assertJsonPath('data.delivery', 'sent')->assertJsonMissingPath('data.test_code');
        Notification::assertSentOnDemand(EmailVerificationCodeMail::class);

        $phoneOnly = $this->practiceOwner(['email' => null]);
        $this->send($this->bearer($phoneOnly))->assertUnprocessable()->assertJsonPath('code', 'email_missing');
    }

    public function test_email_invitations_need_a_verified_email(): void
    {
        config(['legalworkspace.auth.otp.expose_test_code' => true]);
        $owner = $this->practiceOwner();
        $chamber = $this->chamberOf($owner);
        $invitee = $this->practiceOwner(['email' => 'meera@example.com', 'email_verified_at' => null]);

        $uuid = $this->withHeaders($this->bearer($owner))->postJson("/api/v1/chambers/{$chamber->uuid}/invitations", [
            'contact' => 'meera@example.com', 'role' => 'advocate',
        ])->assertCreated()->json('data.invitation.uuid');

        // Unverified: not listed, cannot be accepted, no notice sent; the hint does not reveal the invitation.
        $headers = $this->bearer($invitee);
        $this->withHeaders($headers)->getJson('/api/v1/chamber-invitations')->assertOk()
            ->assertJsonCount(0, 'data.items')->assertJsonPath('data.email_verification_needed', true);
        $this->withHeaders($headers)->postJson("/api/v1/chamber-invitations/{$uuid}/accept")->assertNotFound();
        $this->assertSame(0, $invitee->notifications()->count());

        $code = $this->send($headers)->json('data.test_code');
        $this->withHeaders($headers)->postJson('/api/v1/account/email/verify', ['code' => $code])->assertOk();

        $headers = $this->bearer($invitee);
        $this->withHeaders($headers)->getJson('/api/v1/chamber-invitations')
            ->assertJsonCount(1, 'data.items')->assertJsonPath('data.email_verification_needed', false);
        $this->withHeaders($headers)->postJson("/api/v1/chamber-invitations/{$uuid}/accept")->assertOk();
    }
}

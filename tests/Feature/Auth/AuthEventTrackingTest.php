<?php

namespace Tests\Feature\Auth;

use App\Enums\AuthEventType;
use App\Enums\AuthMethod;
use App\Enums\OtpPurpose;
use App\Enums\PlatformRole;
use App\Enums\SmsDeliveryStatus;
use App\Enums\UserStatus;
use App\Models\AuthEvent;
use App\Models\OtpCode;
use App\Models\SmsDelivery;
use App\Models\User;
use App\Services\Auth\AuthAnalytics;
use App\Services\Auth\AuthEvents;
use App\Services\Otp\OtpDeliveryResult;
use App\Services\Sms\SmsDeliveries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

/**
 * Authentication event and SMS delivery tracking (docs/SUPER_ADMIN_REQUIREMENTS.md, section 6).
 */
class AuthEventTrackingTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    /** @return list<AuthEvent> */
    private function events(AuthEventType $type): array
    {
        return AuthEvent::query()->where('type', $type->value)->orderBy('id')->get()->all();
    }

    /**
     * Every stored tracking row, raw, as one string: used to prove that
     * secrets and personal identifiers never reach these tables.
     */
    private function storedTrackingData(): string
    {
        return json_encode([
            DB::table('auth_events')->get(),
            DB::table('sms_deliveries')->get(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function test_password_sign_in_success_is_recorded_per_channel(): void
    {
        $password = $this->strongPassword();
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $password]);

        $token = $this->postJson('/api/v1/auth/login', ['email' => 'adv@example.test', 'password' => $password])->assertOk()->json('data.token');
        $this->assertNotEmpty($token);
        $this->app['auth']->forgetGuards();
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => 'adv@example.test', 'password' => $password])->assertOk();

        $events = $this->events(AuthEventType::LoginSucceeded);
        $this->assertCount(2, $events);
        $this->assertSame([$user->id, $user->id], array_map(fn ($e) => $e->user_id, $events));
        $this->assertSame([AuthMethod::Password, AuthMethod::Password], array_map(fn ($e) => $e->method, $events));
        $this->assertSame(['app', 'web'], array_map(fn ($e) => $e->channel->value, $events));
        $this->assertSame('user', $events[0]->portal);

        $stored = $this->storedTrackingData();
        $this->assertStringNotContainsString($password, $stored);
        $this->assertStringNotContainsString('adv@example.test', $stored);
        $this->assertStringNotContainsString(explode('|', $token)[1], $stored, 'tokens are never stored');
    }

    public function test_failed_password_sign_ins_store_only_a_keyed_hash_of_the_email(): void
    {
        $password = $this->strongPassword();
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test', 'password' => $password]);

        $this->postJson('/api/v1/auth/login', ['email' => 'Client@Example.test', 'password' => 'wrong-'.$password])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong-'.$password])->assertUnprocessable();

        [$known, $unknown] = $this->events(AuthEventType::LoginFailed);
        $this->assertSame(AuthEvents::INVALID_CREDENTIALS, $known->reason);
        $this->assertSame($user->id, $known->user_id);
        $this->assertNull($unknown->user_id);
        $this->assertSame(AuthEvents::identifierHash('email', 'client@example.test'), $known->identifier_hash, 'emails are normalized before hashing');
        $this->assertSame(64, strlen((string) $unknown->identifier_hash));

        $stored = $this->storedTrackingData();
        foreach (['client@example.test', 'Client@Example.test', 'nobody@example.test', $password] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        $this->assertArrayNotHasKey('identifier_hash', $known->toArray(), 'hashes are hidden from serialization');
    }

    public function test_refusals_decided_after_the_password_check_are_recorded_with_their_reason(): void
    {
        $password = $this->strongPassword();
        $this->makeUser(PlatformRole::Client, ['email' => 'off@example.test', 'password' => $password, 'status' => UserStatus::Suspended]);
        $admin = $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'root@example.test', 'password' => $password]);
        $advocate = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $password]);

        $this->postJson('/api/v1/auth/login', ['email' => 'off@example.test', 'password' => $password])->assertForbidden();
        $this->postJson('/api/v1/auth/login', ['email' => 'root@example.test', 'password' => $password])->assertForbidden();
        $this->postJson('/api/v1/auth/admin/login', ['email' => 'root@example.test', 'password' => $password])->assertForbidden();
        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'adv@example.test', 'password' => $password])->assertUnprocessable();

        $failed = $this->events(AuthEventType::LoginFailed);
        $this->assertSame(
            [AuthEvents::ACCOUNT_INACTIVE, AuthEvents::ADMIN_SIGN_IN_REQUIRED, AuthEvents::ADMIN_WEB_ONLY, AuthEvents::NOT_ADMIN],
            array_map(fn ($e) => $e->reason, $failed),
        );
        $this->assertSame(['user', 'user', 'admin', 'admin'], array_map(fn ($e) => $e->portal, $failed));
        $this->assertSame($admin->id, $failed[1]->user_id);
        $this->assertSame($advocate->id, $failed[3]->user_id);
        $this->assertCount(0, $this->events(AuthEventType::LoginSucceeded));

        $this->app['auth']->forgetGuards();
        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => 'root@example.test', 'password' => $password])->assertOk();
        $success = $this->events(AuthEventType::LoginSucceeded);
        $this->assertCount(1, $success);
        $this->assertSame('admin', $success[0]->portal);
        $this->assertSame('web', $success[0]->channel->value);
    }

    public function test_rate_limited_sign_ins_are_recorded_as_failures(): void
    {
        config(['legalworkspace.auth.login_attempts_per_minute' => 1]);

        $this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'nope-nope'])->assertUnprocessable();
        $this->postJson('/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'nope-nope'])->assertStatus(429);

        $failed = $this->events(AuthEventType::LoginFailed);
        $this->assertSame([AuthEvents::INVALID_CREDENTIALS, AuthEvents::RATE_LIMITED], array_map(fn ($e) => $e->reason, $failed));
        $this->assertSame($failed[0]->identifier_hash, $failed[1]->identifier_hash);
    }

    public function test_registration_counts_as_a_successful_sign_in(): void
    {
        $this->postJson('/api/v1/auth/register/email', [
            'name' => 'New Advocate', 'email' => 'new@example.test', 'password' => $p = $this->strongPassword(),
            'password_confirmation' => $p, 'role' => 'advocate',
        ])->assertCreated();

        $event = $this->events(AuthEventType::LoginSucceeded)[0];
        $this->assertSame(AuthMethod::Password, $event->method);
        $this->assertSame(['registration' => true], $event->properties);
    }

    public function test_the_otp_lifecycle_is_tracked_without_codes_or_phone_numbers(): void
    {
        $user = $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $first = $this->otpSender->lastCodeFor('+919812345678');
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $code = $this->otpSender->lastCodeFor('+919812345678');
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $wrong])->assertUnprocessable();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertOk();

        $requested = $this->events(AuthEventType::OtpRequested);
        $this->assertCount(2, $requested);
        $this->assertSame([['resend' => false, 'delivered' => true], ['resend' => true, 'delivered' => true]], array_map(fn ($e) => $e->properties, $requested));
        $this->assertSame($user->id, $requested[0]->user_id);
        $this->assertSame('superseded', OtpCode::query()->where('tracking_id', $requested[0]->otp_tracking_id)->value('outcome'));

        $failedStep = $this->events(AuthEventType::OtpVerificationFailed)[0];
        $this->assertSame(AuthEvents::WRONG_CODE, $failedStep->reason);
        $this->assertSame($requested[1]->otp_tracking_id, $failedStep->otp_tracking_id);
        $this->assertSame(AuthEvents::INVALID_CODE, $this->events(AuthEventType::LoginFailed)[0]->reason);

        $verified = $this->events(AuthEventType::OtpVerified)[0];
        $this->assertSame($requested[1]->otp_tracking_id, $verified->otp_tracking_id);
        $this->assertSame('verified', OtpCode::query()->where('tracking_id', $verified->otp_tracking_id)->value('outcome'));

        $success = $this->events(AuthEventType::LoginSucceeded)[0];
        $this->assertSame(AuthMethod::Otp, $success->method);
        $this->assertSame('app', $success->channel->value);

        $deliveries = SmsDelivery::query()->orderBy('id')->get();
        $this->assertCount(2, $deliveries);
        $this->assertSame(['fake', 'fake'], $deliveries->pluck('provider')->all());
        $this->assertSame(SmsDeliveryStatus::Logged, $deliveries[0]->status);
        $this->assertSame('otp_login', $deliveries[0]->purpose);
        $this->assertSame('+91', $deliveries[0]->country_code);
        $this->assertSame($user->id, $deliveries[0]->user_id);

        $stored = $this->storedTrackingData();
        foreach ([$first, $code, $wrong, '9812345678'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
    }

    public function test_codes_for_unknown_numbers_are_counted_but_never_sent(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9800000000', 'purpose' => 'login'])->assertOk();

        $event = $this->events(AuthEventType::OtpRequested)[0];
        $this->assertSame(['resend' => false, 'delivered' => false], $event->properties);
        $this->assertNull($event->user_id);
        $this->assertSame(0, SmsDelivery::count());
    }

    public function test_cooldown_and_hourly_limits_are_recorded(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $send = fn () => $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login']);

        $send()->assertOk();
        $send()->assertStatus(429);
        foreach (range(1, 4) as $ignored) {
            $this->travel(61)->seconds();
            $send()->assertOk();
        }
        $this->travel(61)->seconds();
        $send()->assertStatus(429);

        $this->assertSame(
            [AuthEvents::RESEND_COOLDOWN, AuthEvents::HOURLY_LIMIT],
            array_map(fn ($e) => $e->reason, $this->events(AuthEventType::OtpThrottled)),
        );
        $this->assertCount(5, $this->events(AuthEventType::OtpRequested));
    }

    public function test_exhausted_codes_are_closed_and_recorded(): void
    {
        config(['legalworkspace.auth.otp.max_attempts' => 2]);
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $code = $this->otpSender->lastCodeFor('+919812345678');
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 3) as $ignored) {
            $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $wrong])->assertUnprocessable();
        }
        // The right code no longer works once the code is exhausted.
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertUnprocessable();

        $this->assertSame(
            [AuthEvents::WRONG_CODE, AuthEvents::WRONG_CODE, AuthEvents::ATTEMPTS_EXCEEDED, AuthEvents::NO_ACTIVE_CODE],
            array_map(fn ($e) => $e->reason, $this->events(AuthEventType::OtpVerificationFailed)),
        );
        $this->assertSame('attempts_exceeded', OtpCode::first()->outcome);
    }

    public function test_expired_codes_are_recorded_once_by_the_scheduled_command(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $code = $this->otpSender->lastCodeFor('+919812345678');
        // A code from before tracking existed: closed without an event.
        OtpCode::create(['phone' => '+919800000001', 'purpose' => OtpPurpose::Login, 'code_hash' => str_repeat('b', 64), 'expires_at' => now()->subMinute()]);

        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/otp/login', ['phone' => '9812345678', 'code' => $code])->assertUnprocessable();
        $this->assertSame(AuthEvents::CODE_EXPIRED, $this->events(AuthEventType::OtpVerificationFailed)[0]->reason);

        $this->artisan('legalworkspace:record-otp-expiries')->assertSuccessful();
        $this->artisan('legalworkspace:record-otp-expiries')->assertSuccessful();

        $expired = $this->events(AuthEventType::OtpExpired);
        $this->assertCount(1, $expired);
        $tracked = OtpCode::query()->whereNotNull('tracking_id')->first();
        $this->assertSame($tracked->tracking_id, $expired[0]->otp_tracking_id);
        $this->assertTrue($expired[0]->occurred_at->equalTo($tracked->expires_at));
        $this->assertNull($expired[0]->channel, 'recorded by the scheduler, not a request');
        $this->assertSame(['expired', 'expired'], OtpCode::query()->orderBy('id')->pluck('outcome')->all());
    }

    public function test_provider_results_costs_failures_and_delivery_reports_are_recorded(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->otpSender->nextResult = new OtpDeliveryResult('sms-test', SmsDeliveryStatus::Sent, 'msg-1', 1, '0.180000', 'INR');

        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();

        $sent = SmsDelivery::first();
        $this->assertSame(SmsDeliveryStatus::Sent, $sent->status);
        $this->assertNotNull($sent->sent_at);
        $this->assertSame('0.180000', $sent->cost_amount);

        $reports = app(SmsDeliveries::class);
        $this->assertTrue($reports->deliveryReport('sms-test', 'msg-1', SmsDeliveryStatus::Delivered, costAmount: '0.200000', costCurrency: 'INR'));
        $this->assertFalse($reports->deliveryReport('sms-test', 'unknown', SmsDeliveryStatus::Delivered));
        $this->assertSame(SmsDeliveryStatus::Delivered, $sent->fresh()->status);
        $this->assertSame('0.200000', $sent->fresh()->cost_amount, 'the reported final cost replaces the estimate');

        $this->travel(2)->minutes();
        $this->otpSender->failNextWith = 'insufficient_balance';
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertStatus(500);

        $failed = SmsDelivery::query()->latest('id')->first();
        $this->assertSame(SmsDeliveryStatus::Failed, $failed->status);
        $this->assertSame('insufficient_balance', $failed->error_code);
        $this->assertSame(config('legalworkspace.auth.otp.driver'), $failed->provider);

        $summary = app(AuthAnalytics::class)->summary(now()->subDay(), now()->addDay());
        $this->assertSame(1, $summary['otp']['sent']);
        $this->assertSame(1, $summary['otp']['delivered']);
        $this->assertSame(1, $summary['otp']['failed']);
        $this->assertSame([['currency' => 'INR', 'total' => 0.2, 'messages' => 1]], $summary['sms']['cost_by_currency']);
        $this->assertSame(1, $summary['sms']['messages_without_reported_cost']);
    }

    public function test_analytics_counts_unique_users_per_sign_in_method(): void
    {
        $events = app(AuthEvents::class);
        $otpOnly = $this->makeUser(PlatformRole::Client);
        $passwordOnly = $this->makeUser(PlatformRole::Advocate);
        $both = $this->makeUser(PlatformRole::Advocate);

        $events->loginSucceeded($otpOnly, AuthMethod::Otp);
        $events->loginSucceeded($otpOnly, AuthMethod::Otp);
        $events->loginSucceeded($passwordOnly, AuthMethod::Password);
        $events->loginSucceeded($both, AuthMethod::Password);
        $events->loginSucceeded($both, AuthMethod::Otp);
        $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, identifier: 'someone@example.test');

        $summary = app(AuthAnalytics::class)->summary(now()->subHour(), now()->addHour());
        $this->assertSame(5, $summary['logins']['succeeded']);
        $this->assertSame(['otp' => 3, 'password' => 2], $summary['logins']['succeeded_by_method']);
        $this->assertSame(3, $summary['logins']['unique_users']);
        $this->assertSame(['otp_only' => 1, 'password_only' => 1, 'both' => 1], $summary['logins']['unique_users_by_method']);
        $this->assertSame([AuthEvents::INVALID_CREDENTIALS => 1], $summary['logins']['failed_by_reason']);

        $outside = app(AuthAnalytics::class)->summary(now()->addDay(), now()->addDays(2));
        $this->assertSame(0, $outside['logins']['succeeded']);
    }

    public function test_auth_stats_command_prints_the_summary(): void
    {
        $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();

        $this->artisan('legalworkspace:auth-stats')
            ->expectsOutputToContain('"requested": 1')
            ->assertSuccessful();
        $this->artisan('legalworkspace:auth-stats', ['--from' => 'not-a-date'])->assertFailed();
    }

    public function test_old_tracking_rows_are_pruned_by_retention(): void
    {
        config(['legalworkspace.auth.tracking.event_retention_days' => 30, 'legalworkspace.auth.tracking.sms_retention_days' => 60]);
        $user = $this->makeUser(PlatformRole::Client, ['phone' => '+919812345678']);
        app(AuthEvents::class)->loginSucceeded($user, AuthMethod::Otp);
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '9812345678', 'purpose' => 'login'])->assertOk();
        $this->assertSame(2, AuthEvent::count());

        $this->travel(31)->days();
        app(AuthEvents::class)->loginSucceeded($user, AuthMethod::Otp);
        $this->artisan('model:prune', ['--model' => [AuthEvent::class, SmsDelivery::class]])->assertSuccessful();
        $this->assertSame(1, AuthEvent::count(), 'only the recent event is kept');
        $this->assertSame(1, SmsDelivery::count(), 'SMS records are kept longer');

        $this->travel(30)->days();
        $this->artisan('model:prune', ['--model' => [AuthEvent::class, SmsDelivery::class]])->assertSuccessful();
        $this->assertSame(0, SmsDelivery::count());
    }

    public function test_tracking_is_scheduled(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('legalworkspace:record-otp-expiries')
            ->assertSuccessful();
    }

    public function test_permanently_deleted_users_leave_anonymous_history(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        app(AuthEvents::class)->loginSucceeded($user, AuthMethod::Password);

        User::query()->whereKey($user->id)->forceDelete();

        $this->assertSame(1, AuthEvent::count());
        $this->assertNull(AuthEvent::first()->user_id);
    }
}

<?php

namespace Tests\Feature\Phase19\Security;

use App\Enums\AuthMethod;
use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\NotificationDelivery;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Services\Auth\AuthEvents;
use App\Services\Security\SecuritySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D4): suspicious sign-in alerts, notices and the console. */
class SecurityAlertsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->password = $this->strongPassword();
    }

    private function webSignIn(User $user, string $agent, string $ip, string $path = '/api/v1/auth/login'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withHeaders(['User-Agent' => $agent])->withServerVariables(['REMOTE_ADDR' => $ip])
            ->fromWeb()->postJson($path, ['email' => $user->email, 'password' => $this->password]);
    }

    private function notices(User $user, string $kind): int
    {
        return NotificationDelivery::query()->where('user_id', $user->id)->where('channel', 'in_app')->where('kind', $kind)->count();
    }

    public function test_a_website_sign_in_from_a_new_device_and_network_alerts_the_person(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $this->password]);
        $security = $this->adminWith(['security.view']);

        // The first sign-in on record is not "new"; the same device and network again is not either.
        $this->webSignIn($user, self::CHROME, '203.0.113.7')->assertOk();
        $this->webSignIn($user, self::CHROME, '203.0.113.99')->assertOk();
        $this->assertSame(0, SecurityAlert::query()->count());

        $this->webSignIn($user, self::FIREFOX, '198.51.100.20')->assertOk();
        $alert = SecurityAlert::query()->sole();
        $this->assertSame('new_device', $alert->rule->value);
        $this->assertSame('medium', $alert->severity->value);
        $this->assertSame('Firefox · Linux', $alert->device_label);
        $this->assertSame('198.51.100.0/24', $alert->network);
        $this->assertSame('web', $alert->channel);
        $this->assertSame(1, $this->notices($user, 'security_new_sign_in'));
        $this->assertSame(['device' => 'Firefox · Linux'], NotificationDelivery::query()->where('kind', 'security_new_sign_in')->value('params'));
        $this->assertSame(0, $this->notices($security, 'security_alert_admin'), 'medium alerts do not notify admins');

        // Seen now: no second alert. After the window (90 days) the old device counts as new again.
        $this->webSignIn($user, self::FIREFOX, '198.51.100.21')->assertOk();
        $this->assertSame(1, SecurityAlert::query()->count());
        $this->travel(91)->days();
        $this->webSignIn($user, self::CHROME, '203.0.113.7')->assertOk();
        $this->assertSame(2, SecurityAlert::query()->where('rule', 'new_device')->count());
    }

    public function test_an_app_sign_in_keeps_its_own_new_device_notice_only(): void
    {
        $user = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test', 'password' => $this->password]);
        $sign = fn (string $agent) => $this->withHeaders(['User-Agent' => $agent])
            ->postJson('/api/v1/auth/login', ['email' => 'client@example.test', 'password' => $this->password, 'device_name' => 'Phone'])->assertOk();
        $sign('okhttp/4.12.0');
        $sign(self::CHROME);

        $this->assertSame('app', SecurityAlert::query()->sole()->channel);
        $this->assertSame(0, $this->notices($user, 'security_new_sign_in'));
        $this->assertSame(2, $user->notifications()->get()->filter(fn ($n) => ($n->data['kind'] ?? null) === 'account.new_device')->count());
    }

    public function test_failed_attempts_for_an_account_alert_once_an_hour(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $this->password]);
        $events = app(AuthEvents::class);
        foreach (range(1, 9) as $ignored) {
            $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, $user, 'adv@example.test');
        }
        $this->assertSame(0, SecurityAlert::query()->count());

        foreach (range(1, 3) as $ignored) {
            $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, $user, 'adv@example.test');
        }
        $alert = SecurityAlert::query()->where('rule', 'failed_attempts_account')->sole();
        $this->assertSame(3, $alert->occurrences);
        $this->assertSame(12, $alert->details['failures']);
        $this->assertSame(1, $this->notices($user, 'security_failed_attempts'));

        // Failures older than the window do not count; a new hour makes a new alert and a new notice.
        $this->travel(61)->minutes();
        $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, $user, 'adv@example.test');
        $this->assertSame(1, SecurityAlert::query()->where('rule', 'failed_attempts_account')->count());
        foreach (range(1, 9) as $ignored) {
            $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, $user, 'adv@example.test');
        }
        $this->assertSame(2, SecurityAlert::query()->where('rule', 'failed_attempts_account')->count());
        $this->assertSame(2, $this->notices($user, 'security_failed_attempts'));
    }

    public function test_failures_from_one_network_across_accounts_alert_admins_only(): void
    {
        $security = $this->adminWith(['security.view']);
        $outsider = $this->adminWith(['dashboard.view']);
        $events = app(AuthEvents::class);
        // One account alone never makes a network alert.
        foreach (range(1, 30) as $ignored) {
            $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, null, 'one@example.test');
        }
        $this->assertSame(0, SecurityAlert::query()->where('rule', 'failed_attempts_network')->count());
        $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, null, 'two@example.test');

        $alert = SecurityAlert::query()->where('rule', 'failed_attempts_network')->sole();
        $this->assertSame('high', $alert->severity->value);
        $this->assertNull($alert->user_id);
        $this->assertSame('127.0.0.0/24', $alert->network);
        $this->assertSame(['failures' => 31, 'accounts' => 2, 'window_minutes' => 15], $alert->details);
        $this->assertSame(1, $this->notices($security, 'security_alert_admin'));
        $this->assertSame(0, $this->notices($outsider, 'security_alert_admin'));
    }

    public function test_a_console_sign_in_from_a_new_device_is_a_high_alert(): void
    {
        $owner = $this->ownerAdmin();
        $owner->forceFill(['email' => 'owner@example.test', 'password' => $this->password])->save();
        $security = $this->adminWith(['security.view']);

        $this->webSignIn($owner, self::CHROME, '203.0.113.7', '/api/v1/auth/admin/login')->assertOk();
        $this->webSignIn($owner, self::FIREFOX, '198.51.100.20', '/api/v1/auth/admin/login')->assertOk();

        $alert = SecurityAlert::query()->sole();
        $this->assertSame('admin_new_device', $alert->rule->value);
        $this->assertSame('high', $alert->severity->value);
        $this->assertSame(1, $this->notices($owner, 'security_new_sign_in'));
        $this->assertSame(1, $this->notices($security, 'security_alert_admin'));
        // The in-app item links to the alert (uuid only, never text).
        $item = collect($this->asAdmin($security)->getJson('/api/v1/account/notifications')->assertOk()->json('data'))
            ->firstWhere('kind', 'security_alert_admin');
        $this->assertSame(['type' => 'security_alert', 'alert' => (string) $alert->uuid], $item['link']);
        $this->assertSame('High security alert', $item['title']);
    }

    public function test_a_failing_alert_check_never_breaks_a_sign_in(): void
    {
        $settings = Mockery::mock(SecuritySettings::class);
        $settings->shouldReceive('newDeviceDays', 'failedWindowMinutes', 'failedAccountThreshold', 'failedNetworkThreshold', 'twoFactorFailureThreshold')
            ->andThrow(new RuntimeException('settings down'));
        $this->app->instance(SecuritySettings::class, $settings);
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $this->password]);

        $this->webSignIn($user, self::CHROME, '203.0.113.7')->assertOk();
        $this->webSignIn($user, self::FIREFOX, '198.51.100.20')->assertOk();
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => 'adv@example.test', 'password' => 'wrong-password'])->assertUnprocessable();
        $this->assertSame(0, SecurityAlert::query()->count());
    }

    public function test_the_console_lists_acknowledges_and_resolves_alerts(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $this->password]);
        $events = app(AuthEvents::class);
        foreach (range(1, 10) as $ignored) {
            $events->loginFailed(AuthMethod::Password, AuthEvents::INVALID_CREDENTIALS, $user, 'adv@example.test');
        }
        $viewer = $this->adminWith(['security.view']);
        $editor = $this->adminWith(['security.view', 'security.edit']);
        $this->asAdmin($this->adminWith(['dashboard.view']))->getJson('/api/v1/admin/security/alerts')->assertForbidden()
            ->assertJsonPath('meta.permission', 'security.view');

        $list = $this->asAdmin($viewer)->getJson('/api/v1/admin/security/alerts?status=open')->assertOk()
            ->assertJsonPath('data.counts.open', 1)->assertJsonPath('data.pagination.total', 1)->json('data.items.0');
        $this->assertSame('failed_attempts_account', $list['rule']);
        $this->assertSame((string) $user->uuid, $list['user']['uuid']);
        $this->assertSame('advocate', $list['user']['role']);
        $this->assertStringContainsString('•', $list['user']['email']);
        $this->assertSame('127.0.0.0/24', $list['network']);
        $this->assertArrayNotHasKey('dedupe_key', $list);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/security/alerts?severity=high')->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/security/alerts?rule=nope')->assertUnprocessable();
        $this->asAdmin($viewer)->getJson("/api/v1/admin/security/alerts/{$list['uuid']}")->assertOk()->assertJsonPath('data.details.failures', 10);
        $this->asAdmin($viewer)->postJson("/api/v1/admin/security/alerts/{$list['uuid']}/acknowledge")->assertForbidden()
            ->assertJsonPath('meta.permission', 'security.edit');

        $this->asAdmin($editor)->postJson("/api/v1/admin/security/alerts/{$list['uuid']}/acknowledge", ['note' => 'Looking'])->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')->assertJsonPath('data.acknowledged.by', $editor->name);
        $this->asAdmin($editor)->postJson("/api/v1/admin/security/alerts/{$list['uuid']}/acknowledge")->assertStatus(409);
        $this->asAdmin($editor)->postJson("/api/v1/admin/security/alerts/{$list['uuid']}/resolve")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->asAdmin($editor)->postJson("/api/v1/admin/security/alerts/{$list['uuid']}/resolve", ['note' => 'The advocate forgot the password'])->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolved.note', 'The advocate forgot the password');
        $this->asAdmin($editor)->postJson("/api/v1/admin/security/alerts/{$list['uuid']}/resolve", ['note' => 'Again'])->assertStatus(409);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'security.alert_resolved')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'security.alert_acknowledged')->count());
        $this->asAdmin($viewer)->getJson('/api/v1/admin/security/alerts/'.fake()->uuid())->assertNotFound();
    }
}

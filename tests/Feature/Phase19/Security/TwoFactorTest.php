<?php

namespace Tests\Feature\Phase19\Security;

use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\NotificationDelivery;
use App\Models\PlatformAdmin;
use App\Models\SecurityAlert;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Admin\TwoFactor\Totp;
use App\Services\Admin\TwoFactor\TwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route as RouteObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D1, D2): mandatory two-factor for every console admin. */
class TwoFactorTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->password = $this->strongPassword();
    }

    private function totp(): Totp
    {
        return app(Totp::class);
    }

    private function now(string $secret): string
    {
        return $this->totp()->code($secret, $this->totp()->step());
    }

    private function signIn(User $user): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => $user->email, 'password' => $this->password]);
    }

    public function test_the_owner_admin_sets_up_two_factor_before_the_console_opens(): void
    {
        $owner = $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'owner@example.test', 'password' => $this->password]);

        $this->signIn($owner)->assertOk()
            ->assertJsonPath('data.two_factor', 'setup')
            ->assertJsonPath('data.user.admin.session_active', false)
            ->assertJsonPath('data.user.admin.two_factor.required', true)
            ->assertJsonPath('data.user.admin.two_factor.enabled', false)
            ->assertJsonPath('data.user.admin.two_factor.passed', false)
            ->assertJsonPath('data.user.admin.two_factor.pending', true);
        $this->assertAuthenticatedAs($owner, 'web');

        // The password alone opens nothing (the gap of Phase 16 for pure Super Admin accounts is closed).
        $this->fromWeb()->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');
        $this->fromWeb()->getJson('/api/v1/admin/session')->assertOk()
            ->assertJsonPath('data.level', 'owner')->assertJsonPath('data.session_active', false)->assertJsonPath('data.two_factor.pending', true);
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => '123456'])->assertForbidden()->assertJsonPath('code', 'two_factor_setup_required');
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/confirm', ['code' => '123456'])->assertStatus(409)->assertJsonPath('code', 'two_factor_setup_missing');

        $setup = $this->fromWeb()->postJson('/api/v1/admin/two-factor/setup')->assertOk()->json('data');
        $this->assertSame(32, strlen($setup['secret']));
        $this->assertStringStartsWith('otpauth://totp/', $setup['otpauth_uri']);
        $this->assertSame('owner@example.test', $setup['account']);
        $this->assertSame(config('legalworkspace.admin.two_factor.issuer'), $setup['issuer']);
        $this->assertNotSame($setup['secret'], DB::table('platform_admins')->where('user_id', $owner->id)->value('two_factor_secret'), 'stored encrypted');

        $this->fromWeb()->postJson('/api/v1/admin/two-factor/confirm', ['code' => '000000'])->assertUnprocessable()
            ->assertJsonPath('code', 'two_factor_invalid_code')->assertJsonValidationErrors('code');
        $codes = $this->fromWeb()->postJson('/api/v1/admin/two-factor/confirm', ['code' => $this->now($setup['secret'])])->assertOk()
            ->assertJsonPath('data.user.admin.session_active', true)->assertJsonPath('data.user.admin.two_factor.enabled', true)
            ->json('data.recovery_codes');
        $this->assertCount(10, $codes);
        $row = PlatformAdmin::query()->where('user_id', $owner->id)->firstOrFail();
        $this->assertNotContains($codes[0], (array) $row->two_factor_recovery_codes, 'only hashes are stored');
        $this->assertSame(0, $row->two_factor_failures);

        $this->fromWeb()->getJson('/api/v1/admin/dashboard')->assertOk();
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.admin.two_factor.passed', true);
        $this->travel(61)->seconds(); // throttle admin-2fa: five a minute
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/setup')->assertStatus(409)->assertJsonPath('code', 'two_factor_already_enabled');
        $this->assertTrue(AdminAuditLog::query()->where('action', 'admin.two_factor.enabled')->exists());
        // The console session is in the admin sessions overview.
        $this->assertNotNull(UserSession::query()->where('user_id', $owner->id)->whereNull('ended_at')->value('admin_started_at'));

        // The next sign-in asks for a code; a code once used cannot be used again (replay).
        $this->signIn($owner)->assertOk()->assertJsonPath('data.two_factor', 'challenge');
        $this->fromWeb()->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('code', 'two_factor_required');
        $used = $this->now($setup['secret']);
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => $used])->assertOk();
        $this->signIn($owner);
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => $used])->assertUnprocessable()
            ->assertJsonPath('code', 'two_factor_invalid_code');
        $this->travel(31)->seconds();
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => $this->now($setup['secret'])])->assertOk()
            ->assertJsonPath('data.method', 'totp')->assertJsonPath('data.user.admin.session_active', true);
        $this->fromWeb()->getJson('/api/v1/admin/dashboard')->assertOk();

        // A recovery code works once.
        $this->signIn($owner)->assertJsonPath('data.two_factor', 'challenge');
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['recovery_code' => strtoupper($codes[3])])->assertOk()
            ->assertJsonPath('data.method', 'recovery')->assertJsonPath('data.recovery_codes_left', 9);
        $this->travel(61)->seconds(); // throttle auth-admin
        $this->signIn($owner)->assertOk();
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['recovery_code' => $codes[3]])->assertUnprocessable();
        $this->assertTrue(AdminAuditLog::query()->where('action', 'admin.two_factor.recovery_code_used')->exists());
    }

    public function test_five_wrong_codes_raise_a_high_alert_and_the_step_is_rate_limited(): void
    {
        $owner = $this->ownerAdmin();
        $owner->forceFill(['email' => 'owner@example.test', 'password' => $this->password])->save();
        $viewer = $this->adminWith(['security.view']);
        $outsider = $this->adminWith(['dashboard.view']);
        $secret = $this->enableTwoFactor($owner);

        $this->signIn($owner)->assertJsonPath('data.two_factor', 'challenge');
        foreach (range(1, 5) as $ignored) {
            $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => '000000'])->assertUnprocessable();
        }
        $this->assertSame(5, PlatformAdmin::query()->where('user_id', $owner->id)->value('two_factor_failures'));
        $alert = SecurityAlert::query()->where('rule', 'admin_two_factor_failures')->firstOrFail();
        $this->assertSame('high', $alert->severity->value);
        $this->assertSame($owner->id, $alert->user_id);
        $this->assertSame(['failures' => 5], $alert->details);
        foreach ([$owner, $viewer] as $admin) {
            $this->assertTrue(NotificationDelivery::query()->where('user_id', $admin->id)->where('kind', 'security_alert_admin')->exists());
        }
        $this->assertFalse(NotificationDelivery::query()->where('user_id', $outsider->id)->where('kind', 'security_alert_admin')->exists());
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $owner->id)->where('kind', 'security_failed_attempts')->exists());

        // throttle admin-2fa: five a minute.
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => $this->now($secret)])->assertStatus(429);
        $this->travel(2)->minutes();
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => $this->now($secret)])->assertOk();
        $this->assertSame(0, PlatformAdmin::query()->where('user_id', $owner->id)->value('two_factor_failures'));
    }

    public function test_every_console_route_refuses_until_the_code_is_entered(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        $owner = $this->ownerAdmin();
        $this->enableTwoFactor($owner);
        $this->asAdminAwaitingTwoFactor($owner);

        $checked = 0;
        $wrong = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RouteObject $route */
            $admin = collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'admin:'));
            if ($admin === null || $admin === 'admin:pending') {
                continue;
            }
            $uri = $this->fill($route);
            if ($uri === null) {
                continue;
            }
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            $response = $this->json($method, '/'.$uri);
            $checked++;
            if ($response->status() !== 403 || $response->json('code') !== 'two_factor_required') {
                $wrong[] = "{$method} {$uri} → {$response->status()} ".$response->json('code');
            }
        }
        $this->assertGreaterThan(100, $checked);
        $this->assertSame([], $wrong);

        // The pending routes answer.
        $this->getJson('/api/v1/admin/two-factor')->assertOk()->assertJsonPath('data.enabled', true)->assertJsonPath('data.pending', true);
    }

    public function test_recovery_codes_are_regenerated_with_reauthentication(): void
    {
        $owner = $this->ownerAdmin();
        $this->enableTwoFactor($owner);

        $this->asAdmin($owner, reauth: false)->postJson('/api/v1/admin/two-factor/recovery-codes')->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $codes = $this->asAdmin($owner)->postJson('/api/v1/admin/two-factor/recovery-codes')->assertOk()->json('data.recovery_codes');
        $this->assertCount(10, $codes);
        $this->getJson('/api/v1/admin/two-factor')->assertOk()->assertJsonPath('data.recovery_codes_left', 10);
        // The helper's old codes no longer work.
        $this->asAdminAwaitingTwoFactor($owner)->postJson('/api/v1/admin/two-factor/verify', ['recovery_code' => 'aaaaa-bbbbb'])->assertUnprocessable();
    }

    public function test_only_the_owner_resets_another_admins_two_factor(): void
    {
        $owner = $this->ownerAdmin();
        $super = $this->adminWith('super_admin');
        $this->enableTwoFactor($owner);
        $this->enableTwoFactor($super);
        $superRow = PlatformAdmin::query()->where('user_id', $super->id)->firstOrFail();
        $ownerRow = PlatformAdmin::query()->where('user_id', $owner->id)->firstOrFail();
        // The admin is signed in somewhere: that session ends with the reset.
        $this->asAdmin($super)->getJson('/api/v1/admin/session')->assertOk();
        $this->assertSame(1, UserSession::query()->where('user_id', $super->id)->whereNull('ended_at')->count());

        $this->asAdmin($super)->postJson("/api/v1/admin/admins/{$ownerRow->uuid}/reset-two-factor", ['reason' => 'Lost phone'])
            ->assertForbidden()->assertJsonPath('code', 'owner_only');
        $this->asAdmin($owner)->postJson("/api/v1/admin/admins/{$ownerRow->uuid}/reset-two-factor", ['reason' => 'Lost phone'])
            ->assertForbidden()->assertJsonPath('code', 'not_yourself');
        $this->asAdmin($owner, reauth: false)->postJson("/api/v1/admin/admins/{$superRow->uuid}/reset-two-factor", ['reason' => 'Lost phone'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($owner)->postJson("/api/v1/admin/admins/{$superRow->uuid}/reset-two-factor", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asAdmin($owner)->postJson("/api/v1/admin/admins/{$superRow->uuid}/reset-two-factor", ['reason' => 'Lost phone'])->assertOk();

        $superRow->refresh();
        $this->assertNull($superRow->two_factor_secret);
        $this->assertNull($superRow->two_factor_confirmed_at);
        $this->assertSame(0, UserSession::query()->where('user_id', $super->id)->whereNull('ended_at')->count());
        $entry = AdminAuditLog::query()->where('action', 'admins.two_factor_reset')->firstOrFail();
        $this->assertSame('Lost phone', $entry->reason);
        $this->assertSame((string) $superRow->uuid, $entry->target_uuid);
        // The admin list shows the state.
        $items = collect($this->asAdmin($owner)->getJson('/api/v1/admin/admins')->assertOk()->json('data.items'))->keyBy('uuid');
        $this->assertFalse($items[$superRow->uuid]['two_factor']['enabled']);
        $this->assertTrue($items[$ownerRow->uuid]['two_factor']['enabled']);
    }

    public function test_the_server_command_resets_two_factor(): void
    {
        $owner = $this->ownerAdmin();
        $owner->forceFill(['email' => 'owner@example.test'])->save();
        $this->enableTwoFactor($owner);

        $this->artisan('legalworkspace:reset-admin-two-factor', ['email' => 'nobody@example.test', '--force' => true, '--reason' => 'Lost'])->assertFailed();
        $this->artisan('legalworkspace:reset-admin-two-factor', ['email' => 'owner@example.test', '--force' => true, '--reason' => 'x'])->assertFailed();
        $this->artisan('legalworkspace:reset-admin-two-factor', ['email' => 'owner@example.test', '--force' => true, '--reason' => 'Lost phone'])->assertSuccessful();
        $this->assertFalse(PlatformAdmin::query()->where('user_id', $owner->id)->firstOrFail()->hasTwoFactor());
        $this->assertSame('[console] Lost phone', AdminAuditLog::query()->where('action', 'admins.two_factor_reset')->value('reason'));
    }

    public function test_two_factor_can_be_off_only_in_local_and_testing(): void
    {
        $owner = $this->makeUser(PlatformRole::SuperAdmin, ['email' => 'owner@example.test', 'password' => $this->password]);
        config(['legalworkspace.admin.two_factor.required' => false]);
        $this->assertFalse(app(TwoFactor::class)->required());

        // Off (testing only): the password opens the console, as before Phase 19.
        $this->signIn($owner)->assertOk()->assertJsonPath('data.two_factor', null)->assertJsonPath('data.user.admin.session_active', true);
        $this->fromWeb()->getJson('/api/v1/admin/dashboard')->assertOk();
        // An admin who turned it on is still asked for a code.
        $this->enableTwoFactor($owner);
        $this->signIn($owner)->assertJsonPath('data.two_factor', 'challenge');
        $this->fromWeb()->getJson('/api/v1/admin/dashboard')->assertForbidden()->assertJsonPath('code', 'two_factor_required');

        // Production always requires it.
        $this->app['env'] = 'production';
        $this->assertTrue(app(TwoFactor::class)->required());
        $this->app['env'] = 'testing';
    }

    /** The route's URI with every parameter filled by a value its pattern accepts (null when none fits). */
    private function fill(RouteObject $route): ?string
    {
        $uri = $route->uri();
        foreach ($route->parameterNames() as $name) {
            $pattern = $route->wheres[$name] ?? null;
            $value = null;
            foreach ([(string) Str::uuid(), '1', 'rate_limits', 'maintenance', 'privacy', 'en', 'courts', 'mock', 'network'] as $candidate) {
                if ($pattern === null || preg_match('/^(?:'.$pattern.')$/', $candidate)) {
                    $value = $candidate;
                    break;
                }
            }
            if ($value === null) {
                return null;
            }
            $uri = preg_replace('/\{'.$name.'\??\}/', $value, $uri);
        }

        return $uri;
    }
}

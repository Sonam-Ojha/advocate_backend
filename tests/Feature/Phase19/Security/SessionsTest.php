<?php

namespace Tests\Feature\Phase19\Security;

use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\User;
use App\Models\UserSession;
use App\Services\Auth\UserSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D3): website sessions you can see and end; the admin sessions overview. */
class SessionsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Notification::fake();
        $this->password = $this->strongPassword();
    }

    private function advocate(string $email = 'adv@example.test'): User
    {
        return $this->makeUser(PlatformRole::Advocate, ['email' => $email, 'password' => $this->password]);
    }

    /** Signs in from a fresh "browser"; returns that browser's session key. */
    private function browser(User $user, string $agent, string $ip = '203.0.113.7'): string
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->withHeaders(['User-Agent' => $agent])->withServerVariables(['REMOTE_ADDR' => $ip])
            ->fromWeb()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $this->password])->assertOk();

        return (string) session(UserSessions::KEY);
    }

    /** Continues as the browser holding $key. */
    private function as(User $user, string $key): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->actingAs($user->fresh(), 'web');
        $this->withSession([UserSessions::KEY => $key]);

        return $this->fromWeb();
    }

    public function test_devices_list_app_and_website_sessions_and_one_is_ended_from_another(): void
    {
        $user = $this->advocate();
        $user->createToken('Pixel 8', ['*'], now()->addDay());
        $first = $this->browser($user, self::CHROME);
        $second = $this->browser($user, self::FIREFOX, '198.51.100.20');

        $devices = collect($this->as($user, $second)->getJson('/api/v1/account/devices')->assertOk()->json('data'));
        $this->assertSame(['app' => 1, 'web' => 2], $devices->countBy('kind')->sortKeys()->all());
        $web = $devices->where('kind', 'web')->keyBy('name');
        $this->assertSame('203.0.113.0/24', $web['Chrome · Windows']['network']);
        $this->assertFalse($web['Chrome · Windows']['current']);
        $this->assertTrue($web['Firefox · Linux']['current']);
        $this->assertNull($devices->firstWhere('kind', 'app')['network']);
        $this->assertDatabaseMissing('user_sessions', ['key_hash' => $first]); // only the hash is stored

        $this->as($user, $second)->deleteJson('/api/v1/account/sessions/'.$web['Chrome · Windows']['id'])->assertOk();
        $this->as($user, $second)->deleteJson('/api/v1/account/sessions/'.$web['Chrome · Windows']['id'])->assertNotFound();

        // The first browser is refused on its next request; the second goes on.
        $this->as($user, $first)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
        $this->as($user, $second)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('signed_out_elsewhere', UserSession::query()->where('device_label', 'Chrome · Windows')->value('end_reason'));

        // Someone else's session is not found.
        $other = $this->advocate('other@example.test');
        $otherKey = $this->browser($other, self::CHROME);
        $otherUuid = UserSession::query()->where('user_id', $other->id)->value('uuid');
        $this->as($user, $second)->deleteJson("/api/v1/account/sessions/{$otherUuid}")->assertNotFound();
        $this->as($other, $otherKey)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_sign_out_everywhere_and_password_changes_end_website_sessions(): void
    {
        $user = $this->advocate();
        $first = $this->browser($user, self::CHROME);
        $second = $this->browser($user, self::FIREFOX);

        // Password change on the website: the other browser ends, this one stays.
        $new = $this->strongPassword();
        $this->as($user, $second)->putJson('/api/v1/account/password', ['current_password' => $this->password, 'password' => $new, 'password_confirmation' => $new])->assertOk();
        $this->as($user, $first)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
        $this->as($user, $second)->getJson('/api/v1/auth/me')->assertOk();
        $this->password = $new;

        // Sign out everywhere: every website session and app token.
        $third = $this->browser($user, self::CHROME);
        $user->createToken('phone');
        $this->as($user, $third)->postJson('/api/v1/auth/logout-all')->assertOk();
        $this->assertSame(0, UserSession::query()->where('user_id', $user->id)->whereNull('ended_at')->count());
        $this->assertSame(0, $user->tokens()->count());
        $this->as($user, $second)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_ended');
    }

    public function test_a_password_reset_ends_every_website_session(): void
    {
        $user = $this->advocate();
        $key = $this->browser($user, self::CHROME);
        $token = app('auth.password.broker')->createToken($user);
        $new = $this->strongPassword();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/password/reset', ['token' => $token, 'email' => $user->email, 'password' => $new, 'password_confirmation' => $new])->assertOk();

        $this->assertSame('password_reset', UserSession::query()->where('user_id', $user->id)->value('end_reason'));
        $this->as($user, $key)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_an_older_session_gets_a_row_and_is_never_signed_out_by_the_migration(): void
    {
        $user = $this->advocate();
        $this->app['auth']->forgetGuards();
        $this->actingAs($user->fresh(), 'web');
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk();
        $row = UserSession::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertNull($row->ended_at);
        $this->fromWeb()->getJson('/api/v1/account/devices')->assertOk()->assertJsonPath('data.0.kind', 'web')->assertJsonPath('data.0.current', true);
        $this->assertSame(1, UserSession::query()->where('user_id', $user->id)->count(), 'one row per session');

        // Last seen is written at most every five minutes.
        $seen = $row->last_seen_at;
        $this->travel(2)->minutes();
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk();
        $this->assertEquals($seen, $row->fresh()->last_seen_at);
        $this->travel(4)->minutes();
        $this->fromWeb()->getJson('/api/v1/auth/me')->assertOk();
        $this->assertTrue($row->fresh()->last_seen_at->gt($seen));
    }

    public function test_clients_still_have_no_website_session(): void
    {
        $client = $this->makeUser(PlatformRole::Client, ['email' => 'client@example.test', 'password' => $this->password]);
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => 'client@example.test', 'password' => $this->password])
            ->assertForbidden()->assertJsonPath('code', 'client_app_only');
        $this->assertSame(0, UserSession::query()->where('user_id', $client->id)->count());
    }

    public function test_admins_end_an_advocates_sessions_and_suspension_ends_them(): void
    {
        $user = $this->advocate();
        $key = $this->browser($user, self::CHROME);
        $user->createToken('Pixel 8');
        $admin = $this->adminWith(['advocates.view', 'advocates.suspend', 'security.view', 'security.edit']);
        $viewer = $this->adminWith(['advocates.view']);

        $this->asAdmin($viewer)->getJson("/api/v1/admin/people/{$user->uuid}/sessions")->assertForbidden()->assertJsonPath('meta.permission', 'security.view');
        $items = collect($this->asAdmin($admin)->getJson("/api/v1/admin/people/{$user->uuid}/sessions")->assertOk()
            ->assertJsonPath('data.user.role', 'advocate')->json('data.items'));
        $this->assertSame(['app', 'web'], $items->pluck('kind')->sort()->values()->all());
        $web = $items->firstWhere('kind', 'web');
        $this->assertSame('Chrome · Windows', $web['device']);
        $this->assertSame('203.0.113.0/24', $web['network']);

        $this->asAdmin($admin)->postJson("/api/v1/admin/people/{$user->uuid}/sessions/{$web['id']}/end", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asAdmin($admin)->postJson("/api/v1/admin/people/{$user->uuid}/sessions/{$web['id']}/end", ['reason' => 'Shared computer'])->assertOk();
        $app = $items->firstWhere('kind', 'app');
        $this->asAdmin($admin)->postJson("/api/v1/admin/people/{$user->uuid}/sessions/{$app['id']}/end", ['reason' => 'Lost phone'])->assertOk();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(2, AdminAuditLog::query()->where('action', 'security.session_ended')->count());
        $this->as($user, $key)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_ended');

        // Sign out everywhere from the people console ends website sessions too (any session driver).
        $key = $this->browser($user, self::FIREFOX);
        $this->asAdmin($admin)->postJson("/api/v1/admin/advocates/{$user->uuid}/revoke-sessions", ['reason' => 'Compromised'])->assertOk();
        $this->assertSame('admin_revoked', UserSession::query()->where('user_id', $user->id)->latest('id')->value('end_reason'));
        $this->as($user, $key)->getJson('/api/v1/auth/me')->assertUnauthorized();

        $key = $this->browser($user, self::FIREFOX);
        $this->asAdmin($admin)->postJson("/api/v1/admin/advocates/{$user->uuid}/suspend", ['reason' => 'Abuse'])->assertOk();
        $this->assertSame('account_inactive', UserSession::query()->where('user_id', $user->id)->latest('id')->value('end_reason'));

        // Admin accounts are not handled here; unknown people are 404.
        $this->asAdmin($admin)->getJson('/api/v1/admin/people/'.$admin->uuid.'/sessions')->assertNotFound();
    }

    public function test_the_admin_sessions_overview_and_ending_a_console_session(): void
    {
        $owner = $this->ownerAdmin();
        $security = $this->adminWith(['security.view', 'security.edit']);
        $other = $this->adminWith(['dashboard.view']);
        $this->enableTwoFactor($other);
        foreach ([$owner, $other, $security] as $admin) {
            $this->asAdmin($admin)->getJson('/api/v1/admin/session')->assertOk();
        }
        UserSession::query()->update(['admin_started_at' => now()]);

        $items = collect($this->asAdmin($security)->getJson('/api/v1/admin/security/sessions')->assertOk()->json('data.items'));
        $this->assertCount(3, $items);
        $mine = $items->firstWhere('admin.is_me', true);
        $theirs = $items->first(fn ($i) => $i['admin']['name'] === $other->name);
        $ownerItem = $items->firstWhere('admin.is_owner', true);
        $this->assertTrue($theirs['admin']['two_factor_enabled']);
        $this->assertStringContainsString('•', (string) $theirs['admin']['email']);
        $this->assertArrayHasKey('network', $theirs);

        $this->asAdmin($security, reauth: false)->postJson("/api/v1/admin/security/sessions/{$theirs['uuid']}/end", ['reason' => 'Left the team'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($security)->postJson("/api/v1/admin/security/sessions/{$mine['uuid']}/end", ['reason' => 'Test'])
            ->assertForbidden()->assertJsonPath('code', 'not_yourself');
        $this->asAdmin($security)->postJson("/api/v1/admin/security/sessions/{$ownerItem['uuid']}/end", ['reason' => 'Test'])
            ->assertForbidden()->assertJsonPath('code', 'owner_protected');
        $this->asAdmin($security)->postJson("/api/v1/admin/security/sessions/{$theirs['uuid']}/end", ['reason' => 'Left the team'])->assertOk();
        $this->assertNotNull(UserSession::query()->where('uuid', $theirs['uuid'])->value('ended_at'));
        $this->assertSame('Left the team', AdminAuditLog::query()->where('action', 'security.admin_session_ended')->value('reason'));

        $this->asAdmin($this->adminWith(['dashboard.view']))->getJson('/api/v1/admin/security/sessions')->assertForbidden();
    }
}

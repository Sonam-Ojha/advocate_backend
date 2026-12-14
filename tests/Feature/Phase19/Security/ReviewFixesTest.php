<?php

namespace Tests\Feature\Phase19\Security;

use App\Enums\PlatformRole;
use App\Models\PlatformAdmin;
use App\Models\UserSession;
use App\Services\Admin\TwoFactor\Totp;
use App\Services\Auth\UserSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 review fixes: remember-me after an ended session (H1), two-factor lockout (M1), replaced session rows (L4). */
class ReviewFixesTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Notification::fake();
        $this->password = $this->strongPassword();
    }

    public function test_ending_sessions_elsewhere_cancels_every_remember_me_cookie(): void
    {
        // A "remember me" cookie carries the account's remember token; a new token makes every such cookie useless, so an ended
        // browser cannot sign in again from its cookie with a fresh session row (review H1).
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $this->password]);
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $this->password, 'remember' => true])->assertOk();
        $row = UserSession::query()->sole();

        $before = $user->fresh()->remember_token;
        app(UserSessions::class)->endOther($row, UserSessions::SIGNED_OUT_ELSEWHERE);
        $this->assertNotSame($before, $user->fresh()->remember_token);
        $this->assertNotNull($row->fresh()->ended_at);

        $before = $user->fresh()->remember_token;
        app(UserSessions::class)->endAll($user->fresh(), UserSessions::LOGOUT_ALL);
        $this->assertNotSame($before, $user->fresh()->remember_token);

        // The devices page uses endOther.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $this->password])->assertOk();
        $other = UserSession::query()->create(['uuid' => (string) Str::uuid(), 'user_id' => $user->id, 'key_hash' => hash('sha256', 'other'), 'last_seen_at' => now()]);
        $before = $user->fresh()->remember_token;
        $this->fromWeb()->deleteJson('/api/v1/account/sessions/'.$other->uuid)->assertOk();
        $this->assertNotSame($before, $user->fresh()->remember_token);
    }

    public function test_signing_in_again_in_the_same_browser_ends_its_previous_row(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'adv@example.test', 'password' => $this->password]);
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $this->password])->assertOk();
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => $this->password])->assertOk();

        $this->assertSame(1, UserSession::query()->whereNull('ended_at')->count());
        $this->assertSame(UserSessions::REPLACED, UserSession::query()->whereNotNull('ended_at')->sole()->end_reason);
    }

    public function test_ten_wrong_codes_in_a_row_lock_authenticator_codes_until_a_recovery_code(): void
    {
        $owner = $this->ownerAdmin();
        $owner->forceFill(['email' => 'owner@example.test', 'password' => $this->password])->save();
        $secret = $this->enableTwoFactor($owner);
        $totp = app(Totp::class);
        $this->fromWeb()->postJson('/api/v1/auth/admin/login', ['email' => $owner->email, 'password' => $this->password])
            ->assertJsonPath('data.two_factor', 'challenge');

        foreach (range(1, 10) as $i) {
            if ($i === 6) {
                $this->travel(2)->minutes(); // past the per-minute throttle
            }
            $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => '000000'])->assertUnprocessable();
        }
        $this->travel(2)->minutes();
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['code' => $totp->code($secret, $totp->step())])
            ->assertStatus(423)->assertJsonPath('code', 'two_factor_locked')->assertJsonValidationErrors('code');
        $this->assertSame(10, PlatformAdmin::query()->where('user_id', $owner->id)->value('two_factor_failures'));

        // A recovery code still opens the console and unlocks the authenticator codes.
        $this->fromWeb()->postJson('/api/v1/admin/two-factor/verify', ['recovery_code' => 'aaaaa-bbbbb'])->assertOk()
            ->assertJsonPath('data.method', 'recovery');
        $this->assertSame(0, PlatformAdmin::query()->where('user_id', $owner->id)->value('two_factor_failures'));
    }
}

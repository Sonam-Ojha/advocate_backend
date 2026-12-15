<?php

namespace Tests\Feature\Account;

use App\Enums\PlatformRole;
use App\Models\User;
use App\Notifications\Account\NewDeviceSignInNotification;
use App\Notifications\Account\PasswordChangedNotification;
use App\Notifications\Account\WelcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\Support\AuthTestHelpers;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use AuthTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
    }

    private function bearer(User $user): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test', ['*'], now()->addDay())->plainTextToken];
    }

    public function test_registration_sends_only_the_welcome_notice(): void
    {
        Notification::fake();
        $password = $this->strongPassword();

        $this->postJson('/api/v1/auth/register/email', [
            'name' => 'New Advocate', 'email' => 'new@example.test', 'role' => 'advocate',
            'password' => $password, 'password_confirmation' => $password, 'device_name' => 'Pixel',
        ])->assertCreated(); // Clients register only from an invitation (InvitedClientRegistrationTest).

        $user = User::where('email', 'new@example.test')->firstOrFail();
        Notification::assertSentTo($user, WelcomeNotification::class, fn ($n) => $n->kind() === 'account.welcome_advocate');
        Notification::assertNotSentTo($user, NewDeviceSignInNotification::class);
    }

    public function test_app_sign_in_announces_the_device_but_web_sign_in_does_not(): void
    {
        $password = $this->strongPassword();
        // An advocate (website and app); clients get no website session (ClientAppOnlyTest).
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'app@example.test', 'password' => $password]);

        $this->postJson('/api/v1/auth/login', ['email' => 'app@example.test', 'password' => $password, 'device_name' => 'Asha’s iPad'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->fromWeb()->postJson('/api/v1/auth/login', ['email' => 'app@example.test', 'password' => $password])->assertOk();

        $this->assertSame(1, $user->notifications()->count());
        $item = $this->withHeaders($this->bearer($user))->getJson('/api/v1/account/notifications')->assertOk()->json('data.0');
        $this->assertSame('account.new_device', $item['kind']);
        $this->assertSame('New sign-in on Asha’s iPad', $item['title']);
    }

    public function test_password_change_and_reset_leave_a_notice(): void
    {
        $old = $this->strongPassword();
        // An advocate: the reset link (token) is not for clients, who reset with a code in the app (PasswordResetCodeTest).
        $user = $this->makeUser(PlatformRole::Advocate, ['email' => 'pw@example.test', 'password' => $old]);
        $new = $this->strongPassword();

        $this->withHeaders($this->bearer($user))->putJson('/api/v1/account/password', [
            'current_password' => $old, 'password' => $new, 'password_confirmation' => $new,
        ])->assertOk();

        $token = Password::createToken($user->fresh());
        $newer = $this->strongPassword();
        $this->postJson('/api/v1/auth/password/reset', [
            'email' => 'pw@example.test', 'token' => $token, 'password' => $newer, 'password_confirmation' => $newer,
        ])->assertOk();

        $kinds = $user->notifications()->get()->pluck('data.kind')->sort()->values()->all();
        $this->assertSame(['account.password_changed', 'account.password_reset'], $kinds);
    }

    public function test_list_returns_rendered_text_and_unread_count_without_raw_payload(): void
    {
        $user = $this->makeUser(PlatformRole::Advocate);
        $user->notify(new WelcomeNotification(PlatformRole::Advocate));
        $user->notify(new PasswordChangedNotification);

        $response = $this->withHeaders($this->bearer($user))->getJson('/api/v1/account/notifications')->assertOk()
            ->assertJsonPath('meta.unread_count', 2)
            ->assertJsonCount(2, 'data');

        foreach ($response->json('data') as $item) {
            $this->assertSame(['id', 'kind', 'title', 'body', 'link', 'read', 'created_at'], array_keys($item));
            $this->assertNotSame('', $item['title']);
        }
    }

    public function test_unknown_kinds_fall_back_to_a_generic_title(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $user->notifications()->create([
            'id' => (string) str()->uuid(), 'type' => 'legacy', 'data' => ['kind' => 'removed.kind', 'params' => []],
        ]);

        $this->withHeaders($this->bearer($user))->getJson('/api/v1/account/notifications')->assertOk()
            ->assertJsonPath('data.0.title', 'Notification');
    }

    public function test_mark_one_and_all_as_read(): void
    {
        $user = $this->makeUser(PlatformRole::Client);
        $user->notify(new WelcomeNotification(PlatformRole::Client));
        $user->notify(new PasswordChangedNotification);
        $headers = $this->bearer($user);
        $first = $user->notifications()->first();

        $this->withHeaders($headers)->postJson("/api/v1/account/notifications/{$first->id}/read")->assertOk()
            ->assertJsonPath('data.read', true)
            ->assertJsonPath('meta.unread_count', 1);
        $this->assertSame(1, $user->unreadNotifications()->count());

        $this->withHeaders($headers)->postJson('/api/v1/account/notifications/read-all')->assertOk()
            ->assertJsonPath('meta.unread_count', 0);
        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_users_cannot_read_or_mark_someone_elses_notifications(): void
    {
        $owner = $this->makeUser(PlatformRole::Client);
        $owner->notify(new WelcomeNotification(PlatformRole::Client));
        $id = $owner->notifications()->first()->id;
        $other = $this->bearer($this->makeUser(PlatformRole::Client));

        $this->withHeaders($other)->postJson("/api/v1/account/notifications/{$id}/read")->assertNotFound();
        $this->withHeaders($other)->getJson('/api/v1/account/notifications')->assertOk()->assertJsonCount(0, 'data');
        $this->assertNull($owner->notifications()->first()->read_at);
    }

    public function test_notifications_require_authentication(): void
    {
        $this->getJson('/api/v1/account/notifications')->assertUnauthorized();
        $this->postJson('/api/v1/account/notifications/read-all')->assertUnauthorized();
    }
}

<?php

namespace Tests\Feature\Phase18;

use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Platform\AppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 18 stage 1 (docs/PHASE_18_PLAN.md D3–D6): remote settings, maintenance, app versions, registration switches. */
class AppControlTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        app(AppSettings::class)->flush();
    }

    private function controller(): User
    {
        return $this->adminWith(['app_control.view', 'app_control.edit']);
    }

    public function test_config_carries_the_defaults_and_the_admin_view_lists_every_group(): void
    {
        config(['legalworkspace.auth.client_self_registration' => false]);
        $this->getJson('/api/v1/config')->assertOk()
            ->assertJsonPath('data.app.maintenance.enabled', false)
            ->assertJsonPath('data.app.registration.advocates', true)
            ->assertJsonPath('data.app.registration.clients', false)
            ->assertJsonPath('data.app.versions.android.minimum', null);

        $this->asAdmin($this->controller());
        $groups = $this->getJson('/api/v1/admin/app-settings')->assertOk()->json('data.groups');
        $this->assertSame(['maintenance', 'versions', 'registration', 'support'], array_keys($groups));
        $this->assertFalse($groups['registration']['clients']['customized']);
    }

    public function test_maintenance_needs_reauth_blocks_users_and_keeps_sign_in_config_and_the_console_open(): void
    {
        $admin = $this->controller();
        $advocate = $this->practiceOwner();
        $payload = ['values' => ['enabled' => true, 'message_en' => 'Upgrading the servers.', 'message_hi' => 'सर्वर अपग्रेड हो रहे हैं।'], 'reason' => 'Database upgrade'];

        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/app-settings/maintenance', $payload)
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/maintenance', $payload)->assertOk()
            ->assertJsonPath('data.public.maintenance.enabled', true);
        $entry = AdminAuditLog::query()->where('action', 'app_settings.maintenance.updated')->sole();
        $this->assertSame('Database upgrade', $entry->reason);
        $this->assertTrue($entry->changes['after']['enabled']);

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/clients')->assertStatus(503)
            ->assertJsonPath('code', 'maintenance')->assertJsonPath('message', 'Upgrading the servers.');
        $this->withHeaders([...$this->bearer($advocate), 'X-Locale' => 'hi'])->getJson('/api/v1/clients')->assertStatus(503)
            ->assertJsonPath('message', 'सर्वर अपग्रेड हो रहे हैं।');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/auth/me')->assertOk();
        $this->getJson('/api/v1/config')->assertOk()->assertJsonPath('data.app.maintenance.message.en', 'Upgrading the servers.');

        // The console keeps working; switching off needs re-auth too.
        $this->app['auth']->forgetGuards();
        $this->asAdmin($admin)->getJson('/api/v1/admin/app-settings')->assertOk();
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/maintenance', ['values' => ['enabled' => false], 'reason' => 'Done'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/clients')->assertOk();
    }

    public function test_apps_below_the_minimum_version_must_update(): void
    {
        $admin = $this->controller();
        $advocate = $this->practiceOwner();
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/versions', [
            'values' => ['android_minimum' => '2.0', 'android_latest' => '1.5.0'], 'reason' => 'Release',
        ])->assertUnprocessable()->assertJsonValidationErrors('android_minimum');
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/versions', [
            'values' => ['android_store_url' => 'http://example.test/app'], 'reason' => 'Release',
        ])->assertUnprocessable()->assertJsonValidationErrors('android_store_url');
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/versions', [
            'values' => ['android_minimum' => '1.2.0', 'android_latest' => '1.5.0', 'android_store_url' => 'https://example.test/app', 'message_en' => 'Please update.'],
            'reason' => 'Release 1.2',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $old = [...$this->bearer($advocate), 'X-App-Platform' => 'android', 'X-App-Version' => '1.1.9'];
        $this->withHeaders($old)->getJson('/api/v1/clients')->assertStatus(426)->assertJsonPath('code', 'update_required')
            ->assertJsonPath('message', 'Please update.')->assertJsonPath('meta.store_url', 'https://example.test/app')
            ->assertJsonPath('meta.latest', '1.5.0');
        $this->withHeaders($old)->getJson('/api/v1/config')->assertOk();
        $this->withHeaders([...$old, 'X-App-Version' => '1.2.0'])->getJson('/api/v1/clients')->assertOk();
        $this->withHeaders([...$old, 'X-App-Version' => '9.0.0-dev'])->getJson('/api/v1/clients')->assertOk(); // unparsable: let through
        $this->withHeaders([...$old, 'X-App-Platform' => 'ios'])->getJson('/api/v1/clients')->assertOk();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/clients')->assertOk(); // the website sends no version
    }

    public function test_registration_switches_close_self_registration_for_each_role(): void
    {
        $admin = $this->controller();
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/registration', ['values' => ['advocates' => false, 'clients' => false], 'reason' => 'Closed beta'])
            ->assertOk()->assertJsonPath('data.public.registration.advocates', false);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        // The sign-ups below come from the app (clients register only there, #198): drop the console's website headers.
        unset($this->defaultHeaders['Origin'], $this->defaultHeaders['Referer'], $this->defaultHeaders['X-CSRF-TOKEN']);

        $password = $this->strongPassword();
        $form = fn (string $role, string $email) => ['name' => 'New Person', 'email' => $email, 'role' => $role,
            'password' => $password, 'password_confirmation' => $password, 'device_name' => 'Pixel'];
        $this->postJson('/api/v1/auth/register/email', $form('advocate', 'a@example.test'))->assertForbidden()
            ->assertJsonPath('code', 'advocate_registration_disabled');
        // A client without an invitation is refused whatever the switch says (invited clients: InvitedClientRegistrationTest).
        $this->postJson('/api/v1/auth/register/email', $form('client', 'c@example.test'))->assertForbidden()
            ->assertJsonPath('code', 'client_invitation_required');

        // Opening again is not critical (no re-auth needed).
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/app-settings/registration', ['values' => ['advocates' => true, 'clients' => true], 'reason' => 'Open'])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        unset($this->defaultHeaders['Origin'], $this->defaultHeaders['Referer'], $this->defaultHeaders['X-CSRF-TOKEN']);
        $this->postJson('/api/v1/auth/register/email', $form('advocate', 'a@example.test'))->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/auth/register/email', $form('client', 'c@example.test'))->assertForbidden()
            ->assertJsonPath('code', 'client_invitation_required');
    }

    public function test_permissions_and_validation(): void
    {
        $viewer = $this->adminWith(['app_control.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/app-settings')->assertOk();
        $this->asAdmin($viewer)->putJson('/api/v1/admin/app-settings/support', ['values' => ['phone' => '+91 98111 11111'], 'reason' => 'x x'])->assertForbidden();

        $admin = $this->controller();
        $this->app['auth']->forgetGuards();
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/support', ['values' => ['secret_key' => 'x'], 'reason' => 'Try'])->assertUnprocessable();
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/nothing', ['values' => ['a' => 1], 'reason' => 'Try'])->assertUnprocessable();
        $this->asAdmin($admin)->putJson('/api/v1/admin/app-settings/support', ['values' => ['email' => 'help@example.test', 'hours_en' => 'Mon–Fri 10–6'], 'reason' => 'Support desk'])
            ->assertOk()->assertJsonPath('data.groups.support.email.customized', true);
        $this->getJson('/api/v1/config')->assertJsonPath('data.app.support.email', 'help@example.test');

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/admin/app-settings')->assertForbidden();
    }

    public function test_a_broken_settings_store_falls_back_to_the_defaults(): void
    {
        AppSetting::query()->create(['key' => 'maintenance.enabled', 'value' => true]);
        $settings = app(AppSettings::class);
        $settings->flush();
        $this->assertTrue($settings->maintenanceOn());

        $settings->flush();
        Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));
        $this->assertFalse($settings->maintenanceOn());
        $this->assertTrue($settings->registrationOpen(PlatformRole::Advocate));
    }
}

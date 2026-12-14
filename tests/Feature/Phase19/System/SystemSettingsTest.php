<?php

namespace Tests\Feature\Phase19\System;

use App\Models\AdminAuditLog;
use App\Models\AppSetting;
use App\Rules\DocumentFile;
use App\Services\Billing\PlanLimits;
use App\Services\Platform\AppSettings;
use App\Support\RateLimits;
use App\Support\UploadLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D5, D6, D8): rate limits, upload limits, security thresholds and the backup schedule as settings. */
class SystemSettingsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase, SystemTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystem();
    }

    public function test_every_group_lists_its_fields_with_defaults_bounds_and_critical_flags(): void
    {
        $this->asAdmin($this->systemAdmin());

        $limits = $this->getJson('/api/v1/admin/system/settings/rate_limits')->assertOk()->json('data.fields');
        $this->assertSame(array_keys(RateLimits::LIMITS), array_keys($limits));
        $this->assertEquals(['value' => 5, 'default' => 5, 'min' => 1, 'max' => 100, 'critical' => true, 'limiter' => 'auth-login', 'unit' => 'minute', 'refusals_24h' => 0],
            array_intersect_key($limits['auth_login_per_minute'], array_flip(['value', 'default', 'min', 'max', 'critical', 'limiter', 'unit', 'refusals_24h'])));
        $this->assertSame(120, $limits['api_per_minute']['value']);
        $this->assertSame(20, $limits['admin_2fa_per_hour']['value']);
        $this->assertSame('hour', $limits['admin_2fa_per_hour']['unit']);
        $this->assertFalse($limits['chat_send_per_minute']['critical']);

        $uploads = $this->getJson('/api/v1/admin/system/settings/uploads')->assertOk()->json('data.fields');
        $this->assertSame(['documents' => 25, 'chat' => 20, 'photo' => 2, 'verification' => 10, 'support' => 10], array_map(fn ($f) => $f['value'], $uploads));
        $this->assertSame([1, 100], [$uploads['documents']['min'], $uploads['documents']['max']]);

        $security = $this->getJson('/api/v1/admin/system/settings/security')->assertOk()->json('data.fields');
        $this->assertSame(['new_device_days' => 90, 'failed_account_threshold' => 10, 'failed_window_minutes' => 15, 'failed_network_threshold' => 30, 'two_factor_failure_threshold' => 5],
            array_map(fn ($f) => $f['value'], $security));

        $backups = $this->getJson('/api/v1/admin/system/settings/backups')->assertOk()->json('data.fields');
        $this->assertSame(['enabled' => true, 'hour' => 2, 'retention_days' => 14, 'include_files' => false], array_map(fn ($f) => $f['value'], $backups));
        $this->assertSame([0, 23], [$backups['hour']['min'], $backups['hour']['max']]);

        $this->getJson('/api/v1/admin/system/settings/maintenance')->assertNotFound();
        $this->getJson('/api/v1/admin/system/settings/nothing')->assertNotFound();
    }

    public function test_bounds_are_enforced_and_unknown_fields_refused(): void
    {
        $this->asAdmin($this->systemAdmin());
        $this->putJson('/api/v1/admin/system/settings/rate_limits', ['values' => ['chat_send_per_minute' => 0], 'reason' => 'Test'])
            ->assertUnprocessable()->assertJsonValidationErrors('chat_send_per_minute');
        $this->putJson('/api/v1/admin/system/settings/uploads', ['values' => ['documents' => 101], 'reason' => 'Test'])
            ->assertUnprocessable()->assertJsonValidationErrors('documents');
        $this->putJson('/api/v1/admin/system/settings/backups', ['values' => ['hour' => 24], 'reason' => 'Test'])
            ->assertUnprocessable()->assertJsonValidationErrors('hour');
        $this->putJson('/api/v1/admin/system/settings/uploads', ['values' => ['videos' => 5], 'reason' => 'Test'])->assertUnprocessable();
        $this->putJson('/api/v1/admin/system/settings/uploads', ['values' => ['documents' => 5]])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_critical_changes_need_reauth_and_everything_is_audited(): void
    {
        $admin = $this->systemAdmin();
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/system/settings/rate_limits', ['values' => ['auth_login_per_minute' => 8], 'reason' => 'Busy office'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/system/settings/rate_limits', ['values' => ['admin_2fa_per_minute' => 4], 'reason' => 'Tighter'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/system/settings/backups', ['values' => ['enabled' => false], 'reason' => 'Off'])
            ->assertForbidden()->assertJsonPath('code', 'reauth_required');

        // Not critical: a chat limit, an upload limit, backups switched on, an unchanged critical value.
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/system/settings/rate_limits', ['values' => ['chat_send_per_minute' => 90, 'auth_login_per_minute' => 5], 'reason' => 'More chat'])
            ->assertOk()->assertJsonPath('data.fields.chat_send_per_minute.value', 90)->assertJsonPath('data.fields.chat_send_per_minute.customized', true);
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/system/settings/uploads', ['values' => ['documents' => 40], 'reason' => 'Large paper books'])->assertOk();

        $this->asAdmin($admin)->putJson('/api/v1/admin/system/settings/rate_limits', ['values' => ['auth_login_per_minute' => 8], 'reason' => 'Busy office'])
            ->assertOk()->assertJsonPath('data.fields.auth_login_per_minute.value', 8);

        $entry = AdminAuditLog::query()->where('action', 'system_settings.rate_limits.updated')->latest('id')->first();
        $this->assertSame('system', $entry->module);
        $this->assertSame('Busy office', $entry->reason);
        $this->assertSame(['auth_login_per_minute' => 5], $entry->changes['before']);
        $this->assertSame(['auth_login_per_minute' => 8], $entry->changes['after']);
        $this->assertSame(3, AdminAuditLog::query()->where('action', 'like', 'system_settings.%')->count());
    }

    public function test_the_phase_18_endpoint_never_edits_system_groups_and_its_groups_are_unchanged(): void
    {
        $admin = $this->adminWith(['app_control.view', 'app_control.edit', 'system.view', 'system.edit']);
        $this->asAdmin($admin);
        $this->assertSame(['maintenance', 'versions', 'registration', 'support'], array_keys($this->getJson('/api/v1/admin/app-settings')->assertOk()->json('data.groups')));
        $this->putJson('/api/v1/admin/app-settings/uploads', ['values' => ['documents' => 5], 'reason' => 'Nope'])->assertUnprocessable();
        $this->putJson('/api/v1/admin/app-settings/rate_limits', ['values' => ['api_per_minute' => 50], 'reason' => 'Nope'])->assertNotFound();
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_permissions_view_and_edit_are_separate_and_other_modules_are_refused(): void
    {
        $viewer = $this->adminWith(['system.view']);
        $this->asAdmin($viewer)->getJson('/api/v1/admin/system/settings/uploads')->assertOk();
        $this->asAdmin($viewer)->putJson('/api/v1/admin/system/settings/uploads', ['values' => ['documents' => 5], 'reason' => 'Test'])
            ->assertForbidden()->assertJsonPath('code', 'permission_denied');

        $other = $this->adminWith(['app_control.view', 'app_control.edit']);
        $this->asAdmin($other)->getJson('/api/v1/admin/system/settings/uploads')->assertForbidden();
        $this->asAdmin($other)->getJson('/api/v1/admin/system/health')->assertForbidden();

        // The app (bearer token) never reaches the console.
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/admin/system/health')->assertForbidden();
    }

    public function test_a_limiter_follows_its_setting_and_refusals_are_counted_per_limiter(): void
    {
        $admin = $this->systemAdmin();
        $this->asAdmin($admin)->putJson('/api/v1/admin/system/settings/rate_limits', ['values' => ['client_errors_per_minute' => 2], 'reason' => 'Noisy app'])->assertOk();
        $this->assertSame(2, RateLimits::perMinute('client-errors'));

        $this->app['auth']->forgetGuards();
        $report = ['source' => 'web', 'message' => 'TypeError: x is undefined'];
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(202);
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(202);
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(429);

        $this->assertSame(2, RateLimits::refusals24h()['client-errors']);
        $this->assertSame(0, RateLimits::refusals24h()['auth-login']);
        $this->asAdmin($admin)->getJson('/api/v1/admin/system/settings/rate_limits')->assertOk()
            ->assertJsonPath('data.fields.client_errors_per_minute.refusals_24h', 2)
            ->assertJsonPath('data.fields.client_errors_per_minute.value', 2);
    }

    public function test_config_defaults_still_apply_when_nothing_is_stored(): void
    {
        config(['legalworkspace.auth.login_attempts_per_minute' => 2, 'legalworkspace.documents.max_upload_mb' => 7]);
        $this->assertSame(2, RateLimits::perMinute('auth-login'));
        $this->assertSame(30, RateLimits::perMinute('auth-login', 'ip'));
        $this->assertSame(20, RateLimits::perHour('admin-reauth'));
        $this->assertSame(7, UploadLimits::mb('documents'));
        $this->assertSame(2, app(AppSettings::class)->get('rate_limits.auth_login_per_minute'));
    }

    public function test_upload_limits_follow_the_setting_in_rules_config_and_option_payloads(): void
    {
        $this->asAdmin($this->systemAdmin())->putJson('/api/v1/admin/system/settings/uploads', [
            'values' => ['documents' => 1, 'chat' => 3, 'photo' => 4, 'verification' => 5, 'support' => 6], 'reason' => 'Small server',
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/config')->assertOk()
            ->assertJsonPath('data.app.uploads', ['documents' => 1, 'chat' => 3, 'photo' => 4, 'verification' => 5, 'support' => 6])
            ->assertJsonPath('data.documents.max_upload_mb', 1)
            ->assertJsonPath('data.app.maintenance.enabled', false);

        $big = UploadedFile::fake()->create('brief.pdf', 1500, 'application/pdf');
        $validator = Validator::make(['file' => $big], ['file' => [new DocumentFile]]);
        $this->assertTrue($validator->fails());
        $this->assertSame(__('documents.validation.size', ['mb' => 1]), $validator->errors()->first('file'));
        $this->assertSame(1, app(PlanLimits::class)->uploadLimitMb(null));
        $this->assertSame(3, UploadLimits::mb('chat'));
    }
}

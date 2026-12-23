<?php

namespace Tests\Feature\Phase19\System;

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

    public function test_the_phase_18_endpoint_never_edits_system_groups_and_its_groups_are_unchanged(): void
    {
        $admin = $this->adminWith(['app_control.view', 'app_control.edit', 'system.view', 'system.edit']);
        $this->asAdmin($admin);
        $this->assertSame(['maintenance', 'versions', 'registration', 'support'], array_keys($this->getJson('/api/v1/admin/app-settings')->assertOk()->json('data.groups')));
        $this->putJson('/api/v1/admin/app-settings/uploads', ['values' => ['documents' => 5], 'reason' => 'Nope'])->assertUnprocessable();
        $this->putJson('/api/v1/admin/app-settings/rate_limits', ['values' => ['api_per_minute' => 50], 'reason' => 'Nope'])->assertNotFound();
        $this->assertSame(0, AppSetting::query()->count());
    }

    public function test_a_limiter_follows_its_setting_and_refusals_are_counted_per_limiter(): void
    {
        $admin = $this->systemAdmin();
        app(AppSettings::class)->update('rate_limits', ['client_errors_per_minute' => 2], $admin);
        $this->assertSame(2, RateLimits::perMinute('client-errors'));

        $this->app['auth']->forgetGuards();
        $report = ['source' => 'web', 'message' => 'TypeError: x is undefined'];
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(202);
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(202);
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(429)->assertJsonPath('code', 'too_many_requests');
        $this->postJson('/api/v1/client-errors', $report)->assertStatus(429);

        $this->assertSame(2, RateLimits::refusals24h()['client-errors']);
        $this->assertSame(0, RateLimits::refusals24h()['auth-login']);
        $this->assertSame(2, app(AppSettings::class)->get('rate_limits.client_errors_per_minute'));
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
        app(AppSettings::class)->update('uploads', ['documents' => 1, 'chat' => 3, 'verification' => 5, 'support' => 6], $this->systemAdmin());

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/config')->assertOk()
            ->assertJsonPath('data.app.uploads', ['documents' => 1, 'chat' => 3, 'verification' => 5, 'support' => 6])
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

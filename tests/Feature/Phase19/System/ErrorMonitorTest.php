<?php

namespace Tests\Feature\Phase19\System;

use App\Enums\ErrorGroupStatus;
use App\Models\AdminAuditLog;
use App\Models\ErrorGroup;
use App\Models\ErrorOccurrence;
use App\Models\User;
use App\Services\Platform\AppSettings;
use App\Services\System\ErrorMonitor;
use App\Services\System\ErrorText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 19 (docs/PHASE_19_PLAN.md D9): server error capture, cleaning, grouping, regressions, client crash reports, the console. */
class ErrorMonitorTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase, SystemTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSystem();
        Route::middleware('api')->prefix('api/v1')->name('api.v1.')->group(function () {
            Route::get('_phase19/boom', fn () => throw new RuntimeException('Lookup failed for asha@example.com token=abc123secret phone +91 98765 43210 at /cases?client=42'))->name('phase19.boom');
            Route::post('_phase19/invalid', fn () => request()->validate(['name' => 'required']))->name('phase19.invalid');
            Route::get('_phase19/forbidden', fn () => abort(403))->name('phase19.forbidden');
        });
    }

    public function test_server_errors_are_captured_cleaned_grouped_and_announced_once(): void
    {
        $admin = $this->systemAdmin();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/_phase19/boom')->assertStatus(500)->assertJsonPath('code', 'server_error');
        $this->getJson('/api/v1/_phase19/boom')->assertStatus(500);

        $group = ErrorGroup::query()->sole();
        $this->assertSame('server', $group->source->value);
        $this->assertSame(RuntimeException::class, $group->exception_class);
        $this->assertSame('Lookup failed for [email] token=[hidden] phone [number] at /cases', $group->message);
        $this->assertSame('tests/Feature/Phase19/System/ErrorMonitorTest.php', $group->file);
        $this->assertSame('phase19.boom', $group->route_name);
        $this->assertSame('GET', $group->method);
        $this->assertSame(500, $group->status_code);
        $this->assertSame(2, $group->count);
        $this->assertSame(ErrorGroupStatus::Open, $group->status);
        $occurrence = ErrorOccurrence::query()->first();
        $this->assertSame(['phase19.boom', 'GET', 'guest', 'web'], [$occurrence->route_name, $occurrence->method, $occurrence->role, $occurrence->platform]);
        $this->assertSame(2, ErrorOccurrence::query()->count());

        $this->assertSame(1, $this->notices('system_error_alert', $admin));
    }

    public function test_client_side_and_expected_errors_are_not_captured(): void
    {
        $this->postJson('/api/v1/_phase19/invalid', [])->assertUnprocessable();
        $this->getJson('/api/v1/_phase19/forbidden')->assertForbidden();
        $this->getJson('/api/v1/_phase19/missing')->assertNotFound();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->assertSame(0, ErrorGroup::query()->count());

        config(['legalworkspace.system.errors.capture' => false]);
        $this->getJson('/api/v1/_phase19/boom')->assertStatus(500);
        $this->assertSame(0, ErrorGroup::query()->count());
    }

    public function test_the_monitor_never_throws_even_when_its_tables_are_unavailable(): void
    {
        Schema::drop('error_occurrences');
        Schema::drop('error_groups');
        $this->assertNull(app(ErrorMonitor::class)->capture(new RuntimeException('x')));
        $this->getJson('/api/v1/_phase19/boom')->assertStatus(500)->assertJsonPath('code', 'server_error');
    }

    public function test_text_cleaning(): void
    {
        $this->assertSame('Mail to [email] failed', ErrorText::clean('Mail to someone.name+x@court.gov.in failed'));
        $this->assertSame('GET https://api.example.com/v1/cases failed', ErrorText::clean('GET https://api.example.com/v1/cases?token=XYZ&page=2 failed'));
        $this->assertSame('Authorization: [hidden] [token]', ErrorText::clean('Authorization: Bearer eyJhbGciOi.payload.sig'));
        $this->assertSame('sent Bearer [token] header', ErrorText::clean('sent Bearer eyJhbGciOi.payload.sig header'));
        $this->assertSame('password=[hidden] otp: [hidden]', ErrorText::clean('password=hunter2 otp: 123456'));
        $this->assertSame('Case [uuid] missing', ErrorText::clean('Case 9b2f5c1e-1d2a-4f3b-8c4d-5e6f7a8b9c0d missing'));
        $this->assertSame('Call [number] or ([number]', ErrorText::clean('Call 9876543210 or (022) 2345-6789'));
        $this->assertSame('Key [token] rejected', ErrorText::clean('Key sk_live_51HxyzABCdef1234567890 rejected'));
        $this->assertSame('Line 42 of 7 failed', ErrorText::clean("Line 42\n of   7 failed"));
        $this->assertSame(500, mb_strlen(ErrorText::clean(str_repeat('a ', 600))));
        $this->assertSame('/advocate/cases/:id/documents', ErrorText::route('/advocate/cases/9b2f5c1e-1d2a-4f3b-8c4d-5e6f7a8b9c0d/documents?tab=2#x'));
        $this->assertSame('/client/fees/:id', ErrorText::route('/client/fees/123'));
    }

    public function test_client_crash_reports_are_validated_cleaned_grouped_and_kept_open_in_maintenance(): void
    {
        $this->postJson('/api/v1/client-errors', [])->assertUnprocessable()->assertJsonValidationErrors(['source', 'message']);
        $this->postJson('/api/v1/client-errors', ['source' => 'server', 'message' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('source');
        $this->postJson('/api/v1/client-errors', ['source' => 'app', 'message' => 'x', 'app_version' => 'abc'])->assertUnprocessable()->assertJsonValidationErrors('app_version');
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'message' => str_repeat('x', 2001)])->assertUnprocessable();

        $stack = "TypeError: Cannot read properties of undefined\n    at CaseList (https://app.example.com/assets/index-abc.js:12:345?v=1)\n    at render";
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'name' => 'TypeError', 'message' => 'Cannot read item 12 of user ravi@example.com',
            'stack' => $stack, 'route' => '/advocate/cases/9b2f5c1e-1d2a-4f3b-8c4d-5e6f7a8b9c0d?tab=notes'])
            ->assertStatus(202)->assertExactJson(['success' => true, 'data' => ['received' => true]]);
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'name' => 'TypeError', 'message' => 'Cannot read item 13 of user meena@example.com', 'stack' => $stack])
            ->assertStatus(202);

        $group = ErrorGroup::query()->sole();
        $this->assertSame('web', $group->source->value);
        $this->assertSame('Cannot read item 12 of user [email]', $group->message);
        $this->assertSame('at CaseList (/assets/index-abc.js:12:345)', $group->file);
        $this->assertSame('/advocate/cases/:id', $group->route_name);
        $this->assertSame(2, $group->count);
        $this->assertSame('web', ErrorOccurrence::query()->first()->platform);

        // App reports: their own group, platform and version kept.
        $this->withHeaders($this->bearer($this->practiceOwner()))->postJson('/api/v1/client-errors', [
            'source' => 'app', 'name' => 'Error', 'message' => 'Network request failed', 'platform' => 'android', 'app_version' => '1.4.2',
        ])->assertStatus(202);
        $app = ErrorGroup::query()->where('source', 'app')->sole();
        $this->assertSame('1.4.2', $app->release);
        $occurrence = ErrorOccurrence::query()->where('error_group_id', $app->id)->sole();
        $this->assertSame(['android', '1.4.2', 'advocate'], [$occurrence->platform, $occurrence->app_version, $occurrence->role]);

        // Maintenance: crash reports still arrive.
        app(AppSettings::class)->update('maintenance', ['enabled' => true], User::factory()->create());
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'message' => 'During maintenance'])->assertStatus(202);
        $this->assertSame(3, ErrorGroup::query()->count());
    }

    public function test_made_up_crash_reports_cannot_flood_the_admins_or_the_error_table(): void
    {
        $admin = $this->systemAdmin();
        $this->app['auth']->forgetGuards();
        config(['legalworkspace.system.errors.client_new_groups_per_hour' => 4]);

        foreach (['Alpha failed', 'Beta failed', 'Gamma failed'] as $message) {
            $this->postJson('/api/v1/client-errors', ['source' => 'web', 'name' => 'TypeError', 'message' => $message])->assertStatus(202);
        }
        // Three new website groups, one notice for the source in the alert window; the app source has its own notice.
        $this->assertSame(3, ErrorGroup::query()->where('source', 'web')->count());
        $this->assertSame(1, $this->notices('system_error_alert', $admin));
        $this->postJson('/api/v1/client-errors', ['source' => 'app', 'message' => 'Picker failed', 'platform' => 'android'])->assertStatus(202);
        $this->assertSame(2, $this->notices('system_error_alert', $admin));

        // The hourly cap (website and app together) of new crash-report groups is reached: a new one is dropped (same answer), a known one still counts.
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'name' => 'TypeError', 'message' => 'Delta failed'])->assertStatus(202);
        $this->assertSame(0, ErrorGroup::query()->where('message', 'Delta failed')->count());
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'name' => 'TypeError', 'message' => 'Alpha failed'])->assertStatus(202);
        $this->assertSame(2, ErrorGroup::query()->where('message', 'Alpha failed')->sole()->count);

        // Server errors are not limited by the crash-report window.
        $this->getJson('/api/v1/_phase19/boom')->assertStatus(500);
        $this->assertSame(3, $this->notices('system_error_alert', $admin));

        // After the hour, new reports are kept and announced again.
        $this->travel(61)->minutes();
        $this->postJson('/api/v1/client-errors', ['source' => 'web', 'name' => 'TypeError', 'message' => 'Delta failed'])->assertStatus(202);
        $this->assertSame(1, ErrorGroup::query()->where('message', 'Delta failed')->count());
        $this->assertSame(4, $this->notices('system_error_alert', $admin));
    }

    public function test_a_resolved_group_that_returns_is_a_regression_announced_at_most_hourly(): void
    {
        $admin = $this->systemAdmin();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/_phase19/boom');
        $group = ErrorGroup::query()->sole();
        $this->assertSame(1, $this->notices('system_error_alert', $admin));

        $this->asAdmin($admin)->postJson("/api/v1/admin/system/errors/{$group->uuid}/status", ['status' => 'resolved', 'note' => 'Fixed lookup'])
            ->assertOk()->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.status_note', 'Fixed lookup');
        $audit = AdminAuditLog::query()->where('action', 'system.error.status')->sole();
        $this->assertSame(['status' => 'open'], $audit->changes['before']);

        // Back within the hour: open again (regression), no second notice yet.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->getJson('/api/v1/_phase19/boom');
        $group->refresh();
        $this->assertSame(ErrorGroupStatus::Open, $group->status);
        $this->assertNotNull($group->regressed_at);
        $this->assertSame(1, $this->notices('system_error_alert', $admin));

        // Resolved again and back after an hour: announced.
        $group->forceFill(['status' => ErrorGroupStatus::Resolved])->save();
        $this->travel(61)->minutes();
        $this->getJson('/api/v1/_phase19/boom');
        $this->assertSame(2, $this->notices('system_error_alert', $admin));

        // Ignored groups keep counting silently.
        $group->refresh()->forceFill(['status' => ErrorGroupStatus::Ignored])->save();
        $this->travel(2)->hours();
        $this->getJson('/api/v1/_phase19/boom');
        $this->assertSame(ErrorGroupStatus::Ignored, $group->refresh()->status);
        $this->assertSame(4, $group->count);
        $this->assertSame(2, $this->notices('system_error_alert', $admin));
    }

    public function test_console_lists_filters_and_shows_groups_without_personal_data(): void
    {
        $this->getJson('/api/v1/_phase19/boom');
        $this->postJson('/api/v1/client-errors', ['source' => 'app', 'message' => 'Image picker crashed', 'platform' => 'ios']);
        $admin = $this->systemAdmin();

        $this->asAdmin($admin);
        $list = $this->getJson('/api/v1/admin/system/errors')->assertOk()->assertJsonPath('data.pagination.total', 2)
            ->assertJsonPath('data.summary.open', 2)->assertJsonPath('data.summary.new_24h', 2);
        $this->assertEqualsCanonicalizing(['server', 'app'], array_column($list->json('data.items'), 'source'));
        $this->getJson('/api/v1/admin/system/errors?source=app')->assertOk()->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.items.0.message', 'Image picker crashed');
        $this->getJson('/api/v1/admin/system/errors?search=picker%25')->assertOk()->assertJsonPath('data.pagination.total', 0);
        $this->getJson('/api/v1/admin/system/errors?status=resolved')->assertOk()->assertJsonPath('data.pagination.total', 0);

        $uuid = ErrorGroup::query()->where('source', 'server')->value('uuid');
        $detail = $this->getJson("/api/v1/admin/system/errors/{$uuid}")->assertOk()
            ->assertJsonPath('data.occurrences.0.role', 'guest')->assertJsonPath('data.occurrences_24h', 1)->json('data');
        $this->assertArrayNotHasKey('fingerprint', $detail);
        $this->assertArrayNotHasKey('user_id', $detail['occurrences'][0]);
        $this->assertArrayNotHasKey('ip_address', $detail['occurrences'][0]);
        $this->getJson('/api/v1/admin/system/errors/'.fake()->uuid())->assertNotFound();
        $this->postJson("/api/v1/admin/system/errors/{$uuid}/status", ['status' => 'closed'])->assertUnprocessable();

        $viewer = $this->adminWith(['system.view']);
        $this->asAdmin($viewer)->getJson("/api/v1/admin/system/errors/{$uuid}")->assertOk();
        $this->asAdmin($viewer)->postJson("/api/v1/admin/system/errors/{$uuid}/status", ['status' => 'ignored'])->assertForbidden();
    }

    public function test_old_occurrences_are_pruned_and_groups_kept(): void
    {
        $this->getJson('/api/v1/_phase19/boom');
        $this->travel(31)->days();
        $this->artisan('legalworkspace:prune-system-records')->assertSuccessful();
        $this->assertSame(0, ErrorOccurrence::query()->count());
        $this->assertSame(1, ErrorGroup::query()->count());
    }
}

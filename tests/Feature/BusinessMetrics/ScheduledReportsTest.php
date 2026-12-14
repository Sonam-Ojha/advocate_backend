<?php

namespace Tests\Feature\BusinessMetrics;

use App\Enums\ReportFrequency;
use App\Enums\ReportType;
use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\NotificationDelivery;
use App\Models\PlatformAdmin;
use App\Models\ReportRun;
use App\Models\ReportSchedule;
use App\Models\User;
use App\Services\Admin\AdminAccess;
use App\Services\Reports\ReportCalendar;
use App\Services\Reports\ReportDataSources;
use App\Services\Reports\ReportRunner;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 group D2 (D18, §23): schedules, due logic, one run per period, recipient re-check, private files and downloads. */
class ScheduledReportsTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, BillingTestHelpers, BusinessMetricsTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00'); // 15:30 on Saturday 12 December in India
        config(['legalworkspace.analytics.currency' => 'INR', 'legalworkspace.analytics.timezone' => 'Asia/Kolkata', 'legalworkspace.reports.disk' => 'reports']);
        Storage::fake('reports');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function editor(array $extra = []): User
    {
        return $this->adminWith(['reports.view', 'reports.edit', 'analytics.view', ...$extra]);
    }

    /** @param array<string, mixed> $body */
    private function createSchedule(User $editor, array $body): array
    {
        return $this->asAdmin($editor)->postJson('/api/v1/admin/reports/schedules', [
            'name' => 'Daily revenue', 'type' => 'revenue', 'frequency' => 'daily', 'run_time' => '07:00', 'timezone' => 'Asia/Kolkata',
            'format' => 'csv', 'channel' => 'in_app', ...$body,
        ])->assertCreated()->json('data');
    }

    private function schedule(array $attributes): ReportSchedule
    {
        return new ReportSchedule(['run_time' => '07:00', 'timezone' => 'Asia/Kolkata', ...$attributes]);
    }

    public function test_due_dates_and_periods_follow_the_frequency(): void
    {
        $calendar = app(ReportCalendar::class);
        $now = CarbonImmutable::now();
        $check = function (array $attributes, string $occurrence, string $from, string $to) use ($calendar, $now) {
            $s = $this->schedule($attributes);
            $at = $calendar->latestOccurrence($s, $now);
            $this->assertSame($occurrence, $at?->format('Y-m-d H:i'));
            $this->assertSame(['from' => $from, 'to' => $to], $calendar->periodFor($s, $at));
        };
        $check(['frequency' => ReportFrequency::Daily], '2026-12-12 07:00', '2026-12-11', '2026-12-11');
        $check(['frequency' => ReportFrequency::Daily, 'run_time' => '18:00'], '2026-12-11 18:00', '2026-12-10', '2026-12-10'); // not yet today
        $check(['frequency' => ReportFrequency::Weekly, 'days_of_week' => [1]], '2026-12-07 07:00', '2026-11-30', '2026-12-06');
        $check(['frequency' => ReportFrequency::Monthly, 'days_of_month' => [1]], '2026-12-01 07:00', '2026-11-01', '2026-11-30');
        $check(['frequency' => ReportFrequency::Monthly, 'days_of_month' => [31]], '2026-11-30 07:00', '2026-10-31', '2026-11-29'); // clamped
        $check(['frequency' => ReportFrequency::Custom, 'days_of_week' => [3], 'days_of_month' => [10]], '2026-12-10 07:00', '2026-12-09', '2026-12-09');
        $check(['frequency' => ReportFrequency::Daily, 'timezone' => 'UTC'], '2026-12-12 07:00', '2026-12-11', '2026-12-11');

        $this->assertSame('2026-12-13 07:00', $calendar->nextOccurrence($this->schedule(['frequency' => ReportFrequency::Daily]), $now)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-14 07:00', $calendar->nextOccurrence($this->schedule(['frequency' => ReportFrequency::Weekly, 'days_of_week' => [1]]), $now)->format('Y-m-d H:i'));
    }

    public function test_schedules_validate_recipients_metrics_and_permissions(): void
    {
        $editor = $this->editor();
        $reader = $this->adminWith(['reports.view', 'analytics.view']);
        $noData = $this->adminWith(['reports.view']);

        $created = $this->createSchedule($editor, ['recipients' => [$reader->uuid, $editor->uuid], 'metrics' => ['period', 'net_minor']]);
        $this->assertSame('revenue', $created['type']);
        $this->assertSame('analytics.view', $created['permission']);
        $this->assertSame(['period', 'net_minor'], $created['metrics']);
        $this->assertTrue(collect($created['recipients'])->every(fn ($r) => $r['allowed']));
        $this->assertNotNull($created['next_run_at']);
        $this->assertArrayNotHasKey('id', $created);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'reports.schedule_create')->exists());

        $post = fn (array $body) => $this->asAdmin($editor)->postJson('/api/v1/admin/reports/schedules', [
            'name' => 'Report', 'type' => 'revenue', 'frequency' => 'daily', 'format' => 'csv', 'recipients' => [$reader->uuid], ...$body,
        ]);
        $post(['recipients' => [$noData->uuid]])->assertStatus(422)->assertJsonValidationErrors('recipients');
        $post(['recipients' => [$this->practiceOwner()->uuid]])->assertStatus(422)->assertJsonValidationErrors('recipients');
        $post(['metrics' => ['account_name']])->assertStatus(422);
        $post(['frequency' => 'custom'])->assertStatus(422)->assertJsonValidationErrors('days_of_week');
        $post(['frequency' => 'monthly', 'days_of_month' => [1, 15]])->assertStatus(422);
        $post(['format' => 'xlsx'])->assertStatus(422);
        $post(['run_time' => '25:00'])->assertStatus(422);
        $post(['type' => 'expenses', 'recipients' => [$editor->uuid]])->assertForbidden()->assertJsonPath('code', 'permission_not_held')
            ->assertJsonPath('meta.permission', 'expenses.view');

        $uuid = $created['uuid'];
        $this->asAdmin($editor)->patchJson("/api/v1/admin/reports/schedules/{$uuid}", ['type' => 'expenses'])->assertStatus(422);
        $paused = $this->asAdmin($editor)->patchJson("/api/v1/admin/reports/schedules/{$uuid}", ['active' => false, 'format' => 'pdf'])->assertOk()->json('data');
        $this->assertFalse($paused['active']);
        $this->assertNull($paused['next_run_at']);
        $this->assertSame('pdf', $paused['format']);

        $this->asAdmin($editor)->deleteJson("/api/v1/admin/reports/schedules/{$uuid}")->assertOk()->assertJsonPath('data.archived', true);
        $this->assertNotNull(ReportSchedule::query()->where('uuid', $uuid)->value('archived_at')); // archived, not deleted
        $this->assertSame(0, $this->asAdmin($editor)->getJson('/api/v1/admin/reports/schedules')->json('data.pagination.total'));
        $this->assertSame(1, $this->asAdmin($editor)->getJson('/api/v1/admin/reports/schedules?status=archived')->json('data.pagination.total'));
        $this->asAdmin($editor)->patchJson("/api/v1/admin/reports/schedules/{$uuid}", ['name' => 'Again'])->assertStatus(409)->assertJsonPath('code', 'report_schedule_archived');

        // Module permissions: reading is not editing, analytics is not reports, advocates never.
        $this->asAdmin($reader)->postJson('/api/v1/admin/reports/schedules', [])->assertForbidden()->assertJsonPath('meta.permission', 'reports.edit');
        $this->asAdmin($reader)->getJson('/api/v1/admin/reports/types')->assertOk()->assertJsonCount(count(ReportType::cases()), 'data.types');
        $this->asAdmin($this->adminWith(['analytics.view']))->getJson('/api/v1/admin/reports/schedules')->assertForbidden();
        $this->withHeaders($this->bearer($this->practiceOwner()))->getJson('/api/v1/admin/reports/schedules')->assertForbidden();
    }

    public function test_due_runs_are_generated_once_and_only_delivered_to_recipients_who_still_hold_the_permission(): void
    {
        $plan = $this->billingPlan();
        $this->pay($this->practiceOwner(), $plan, 99900, '2026-12-12 08:00:00');
        $editor = $this->editor();
        $keeps = $this->adminWith(['reports.view', 'analytics.view']);
        $loses = $this->adminWith(['reports.view', 'analytics.view']);
        $schedule = $this->createSchedule($editor, ['recipients' => [$keeps->uuid, $loses->uuid]]);

        // Created after today's 07:00 run time: nothing is due before tomorrow (no back-filled periods).
        $this->artisan('legalworkspace:queue-scheduled-reports')->assertSuccessful();
        $this->assertSame(0, ReportRun::query()->count());

        // The second recipient loses the analytics permission before the report is delivered.
        $role = PlatformAdmin::query()->where('user_id', $loses->id)->sole()->role;
        AdminRole::query()->whereKey($role->id)->update(['permissions' => json_encode(['reports.view'])]);
        app(AdminAccess::class)->forget();

        Carbon::setTestNow('2026-12-13 02:00:00'); // 07:30 in India
        $this->artisan('legalworkspace:queue-scheduled-reports')->assertSuccessful();
        $this->artisan('legalworkspace:queue-scheduled-reports')->assertSuccessful(); // a second run of the command
        app(ReportRunner::class)->queueDue(CarbonImmutable::now()); // and a second server
        $this->assertSame(1, ReportRun::query()->count());

        $run = ReportRun::query()->sole();
        $this->assertSame('completed', $run->status->value);
        $this->assertSame('schedule', $run->trigger);
        $this->assertSame(['2026-12-12', '2026-12-12'], [$run->periodStart(), $run->periodEnd()]);
        $this->assertSame(1, $run->row_count);
        Storage::disk('reports')->assertExists($run->file_path);
        $this->assertStringStartsWith('business-reports/', $run->file_path);
        $csv = Storage::disk('reports')->get($run->file_path);
        $this->assertStringStartsWith('period,gross_minor,discounts_minor', $csv);
        $this->assertStringContainsString('2026-12-12,99900,0,0,99900,0,99900,1,INR', $csv);

        $this->assertSame(1, $run->recipients_notified);
        $this->assertSame(1, $run->recipients_skipped);
        $this->assertTrue(NotificationDelivery::query()->where('user_id', $keeps->id)->where('kind', 'business_reports.ready')->exists());
        $this->assertFalse(NotificationDelivery::query()->where('user_id', $loses->id)->exists());

        // Generating again does nothing (only a queued run is claimed); the next day is a new period.
        app(ReportRunner::class)->generate($run->id);
        $this->assertSame(1, NotificationDelivery::query()->where('kind', 'business_reports.ready')->count());
        Carbon::setTestNow('2026-12-14 02:00:00');
        $this->artisan('legalworkspace:queue-scheduled-reports')->assertSuccessful();
        $this->assertSame(['2026-12-12', '2026-12-13'], ReportRun::query()->orderBy('id')->get()->map->periodStart()->all());

        $history = $this->asAdmin($editor)->getJson("/api/v1/admin/reports/runs?schedule={$schedule['uuid']}")->assertOk()->json('data');
        $this->assertSame(2, $history['pagination']['total']);
        $this->assertTrue($history['items'][0]['downloadable']);
        $this->assertArrayNotHasKey('file_path', $history['items'][0]);

        // Paused and archived schedules are not run.
        $this->asAdmin($editor)->patchJson("/api/v1/admin/reports/schedules/{$schedule['uuid']}", ['active' => false])->assertOk();
        Carbon::setTestNow('2026-12-15 02:00:00');
        $this->artisan('legalworkspace:queue-scheduled-reports')->assertSuccessful();
        $this->assertSame(2, ReportRun::query()->count());
    }

    public function test_run_now_refuses_duplicates_and_retries_failed_runs(): void
    {
        $editor = $this->editor();
        $schedule = $this->createSchedule($editor, ['recipients' => [$editor->uuid], 'frequency' => 'weekly', 'days_of_week' => [1]]);
        $url = "/api/v1/admin/reports/schedules/{$schedule['uuid']}/run";

        $run = $this->asAdmin($editor)->postJson($url)->assertStatus(202)->json('data');
        $this->assertSame(['2026-11-30', '2026-12-06', 'manual', 'completed'], [$run['period_start'], $run['period_end'], $run['trigger'], $run['status']]);
        $this->asAdmin($editor)->postJson($url)->assertStatus(409)->assertJsonPath('code', 'report_run_exists')->assertJsonPath('meta.run', $run['uuid']);

        ReportRun::query()->where('uuid', $run['uuid'])->update(['status' => 'failed', 'error_code' => 'generation_failed']);
        $again = $this->asAdmin($editor)->postJson($url)->assertStatus(202)->json('data');
        $this->assertSame($run['uuid'], $again['uuid']);
        $this->assertSame('completed', $again['status']);
        $this->assertNull($again['error_code']);

        $custom = $this->asAdmin($editor)->postJson($url, ['from' => '2026-11-01', 'to' => '2026-11-30'])->assertStatus(202)->json('data');
        $this->assertSame(['2026-11-01', '2026-11-30'], [$custom['period_start'], $custom['period_end']]);
        $this->asAdmin($editor)->postJson($url, ['from' => '2026-12-01', 'to' => '2026-12-31'])->assertStatus(422);
        $this->asAdmin($editor)->postJson($url, ['from' => '2026-12-05'])->assertStatus(422);
        $this->assertSame(2, ReportRun::query()->count());
    }

    public function test_every_report_type_reads_its_source_and_a_missing_source_is_unavailable(): void
    {
        $owner = $this->editor(array_values(array_unique(array_map(fn (ReportType $t) => $t->permission()->value, ReportType::cases()))));
        $a = $this->practiceOwner();
        $this->pay($a, $this->billingPlan(), 99900, '2026-12-08 10:00:00');
        DB::table('subscriptions')->insert(['uuid' => (string) Str::uuid(), 'user_id' => $a->id, 'status' => 'active', 'source' => 'payment',
            'ends_at' => '2026-12-20 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $sources = app(ReportDataSources::class);
        foreach (ReportType::cases() as $type) {
            $s = $this->createSchedule($owner, ['type' => $type->value, 'recipients' => [$owner->uuid], 'name' => $type->value,
                'frequency' => 'weekly', 'days_of_week' => [1], 'filters' => ['days_ahead' => 30]]);
            $r = $this->asAdmin($owner)->postJson("/api/v1/admin/reports/schedules/{$s['uuid']}/run")->assertStatus(202)->json('data');
            $this->assertSame('completed', $r['status'], $type->value);
            $csv = Storage::disk('reports')->get(ReportRun::query()->where('uuid', $r['uuid'])->value('file_path'));
            $this->assertStringStartsWith(implode(',', $sources->columns($type)), $csv, $type->value);
        }
        $this->assertSame(1, ReportRun::query()->whereHas('schedule', fn ($q) => $q->where('type', 'upcoming_expiries'))->value('row_count'));

        // A type whose data source does not exist is recorded as unavailable, never filled with made-up figures.
        Schema::drop('business_expenses');
        $this->assertSame('source_not_built', $sources->unavailableReason(ReportType::Expenses));
        $s = $this->createSchedule($owner, ['type' => 'expenses', 'recipients' => [$owner->uuid], 'name' => 'Expenses']);
        $r = $this->asAdmin($owner)->postJson("/api/v1/admin/reports/schedules/{$s['uuid']}/run")->assertStatus(202)->json('data');
        $this->assertSame(['unavailable', 'source_not_built', false, 0], [$r['status'], $r['error_code'], $r['downloadable'], $r['recipients_notified']]);
        $types = collect($this->asAdmin($owner)->getJson('/api/v1/admin/reports/types')->json('data.types'))->keyBy('type');
        $this->assertFalse($types['expenses']['available']);
        $this->assertTrue($types['revenue']['available']);
    }

    public function test_download_needs_the_type_permission_and_reauth_and_is_not_cached(): void
    {
        $editor = $this->editor(['payments.view']);
        $failedBy = $this->practiceOwner(['name' => '=HYPERLINK("http://x")', 'email' => 'person.one@example.test']);
        $this->pay($failedBy, $this->billingPlan(), 49900, '2026-12-09 10:00:00', ['status' => 'failed', 'failure_code' => 'card_declined']);

        $csvSchedule = $this->createSchedule($editor, ['type' => 'payment_failures', 'frequency' => 'weekly', 'days_of_week' => [1], 'recipients' => [$editor->uuid],
            'metrics' => ['account_name', 'account_email', 'amount_minor', 'failure_code']]);
        $run = $this->asAdmin($editor)->postJson("/api/v1/admin/reports/schedules/{$csvSchedule['uuid']}/run", ['from' => '2026-12-01', 'to' => '2026-12-10'])
            ->assertStatus(202)->json('data');
        $this->assertSame(1, $run['row_count']);
        $url = "/api/v1/admin/reports/runs/{$run['uuid']}/download";

        $this->asAdmin($editor, reauth: false)->get($url)->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $response = $this->asAdmin($editor)->get($url)->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('payment_failures-2026-12-01-2026-12-10.csv', (string) $response->headers->get('Content-Disposition'));
        $csv = $response->streamedContent();
        $this->assertStringStartsWith('account_name,account_email,amount_minor,failure_code', $csv);
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"http://x\"\")\"", $csv); // formula guard
        $this->assertStringNotContainsString('person.one@', $csv); // masked contact
        $this->assertStringContainsString(',49900,card_declined', $csv);
        $this->assertTrue(AdminAuditLog::query()->where('action', 'reports.download')->exists());

        // Reports access without the data's permission (payments.view) is not enough; nor is the data without reports access.
        $this->asAdmin($this->adminWith(['reports.view', 'analytics.view']))->get($url)->assertForbidden()->assertJsonPath('code', 'permission_not_held');
        $this->asAdmin($this->adminWith(['payments.view']))->get($url)->assertForbidden()->assertJsonPath('meta.permission', 'reports.view');
        $this->withHeaders($this->bearer($this->practiceOwner()))->get($url)->assertForbidden();

        // A run without a file yet cannot be downloaded.
        ReportRun::query()->where('uuid', $run['uuid'])->update(['status' => 'queued']);
        $this->asAdmin($editor)->get($url)->assertStatus(409)->assertJsonPath('code', 'report_file_not_ready');

        // PDF format.
        $pdfSchedule = $this->createSchedule($editor, ['name' => 'Monthly revenue', 'frequency' => 'monthly', 'days_of_month' => [1], 'format' => 'pdf', 'recipients' => [$editor->uuid]]);
        $pdfRun = $this->asAdmin($editor)->postJson("/api/v1/admin/reports/schedules/{$pdfSchedule['uuid']}/run")->assertStatus(202)->json('data');
        $this->assertSame(['2026-11-01', '2026-11-30', 30], [$pdfRun['period_start'], $pdfRun['period_end'], $pdfRun['row_count']]);
        $pdf = $this->asAdmin($editor)->get("/api/v1/admin/reports/runs/{$pdfRun['uuid']}/download")->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
    }
}

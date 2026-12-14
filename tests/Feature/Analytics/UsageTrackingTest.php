<?php

namespace Tests\Feature\Analytics;

use App\Enums\PlatformRole;
use App\Services\Analytics\FeatureRouteMap;
use App\Services\Analytics\UsageFlush;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\Phase15TestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 17 (D14): activity days and feature usage counters — once per day, cache only, no content, retention. */
class UsageTrackingTest extends TestCase
{
    use AdminTestHelpers, AuthTestHelpers, Phase15TestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Carbon::setTestNow('2026-12-12 10:00:00'); // 15:30 in Asia/Kolkata
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function flush(): void
    {
        app(UsageFlush::class)->flush();
    }

    public function test_activity_is_written_once_per_user_day_and_platform(): void
    {
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);
        foreach (range(1, 3) as $i) {
            $this->withHeaders($headers)->getJson('/api/v1/cases')->assertOk();
        }
        // Nothing reaches the database until the flush.
        $this->assertSame(0, DB::table('user_activity_days')->count());
        $this->flush();
        $this->flush(); // idempotent

        $rows = DB::table('user_activity_days')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('2026-12-12', substr((string) $rows[0]->date, 0, 10));
        $this->assertSame('api', $rows[0]->platform);

        // Another platform the same day is its own row; the app header and the user agent decide it.
        $this->withHeaders([...$headers, 'X-Client-Platform' => 'android'])->getJson('/api/v1/cases')->assertOk();
        $this->withHeaders([...$headers, 'X-Client-Platform' => '', 'User-Agent' => 'LegalWorkspace/1 CFNetwork/1490 Darwin/23.0.0'])->getJson('/api/v1/cases')->assertOk();
        $this->flush();
        $this->assertEqualsCanonicalizing(['api', 'android', 'ios'], DB::table('user_activity_days')->pluck('platform')->all());

        // The next day (platform timezone) is a new row.
        Carbon::setTestNow('2026-12-12 19:00:00'); // 00:30 on 13 December in Asia/Kolkata
        $this->withHeaders($headers)->getJson('/api/v1/cases')->assertOk();
        $this->flush();
        $this->assertSame(1, DB::table('user_activity_days')->where('date', '2026-12-13')->count());
    }

    public function test_web_cookie_session_counts_as_web(): void
    {
        $advocate = $this->practiceOwner();
        $this->app['auth']->forgetGuards();
        $this->actingAs($advocate, 'web');
        $this->fromWeb()->getJson('/api/v1/cases')->assertOk();
        $this->flush();
        $this->assertSame(['web'], DB::table('user_activity_days')->pluck('platform')->all());
    }

    public function test_feature_events_and_distinct_users_are_counted_from_the_route_name(): void
    {
        $a = $this->practiceOwner();
        $b = $this->practiceOwner();
        $client = $this->makeUser(PlatformRole::Client);
        foreach (range(1, 3) as $i) {
            $this->withHeaders($this->bearer($a))->getJson('/api/v1/cases')->assertOk();
        }
        $this->flush();
        $this->withHeaders($this->bearer($a))->getJson('/api/v1/cases')->assertOk(); // after a flush: added to the same row
        $this->withHeaders($this->bearer($b))->getJson('/api/v1/cases')->assertOk();
        $this->withHeaders($this->bearer($b))->getJson('/api/v1/clients')->assertOk();
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/dashboard/client')->assertOk(); // not a mapped feature
        $this->flush();

        $this->assertSame(4, (int) DB::table('feature_usage_users')->where(['feature' => 'cases', 'user_id' => $a->id])->value('events'));
        $cases = DB::table('feature_usage_daily')->where(['feature' => 'cases', 'role' => 'advocate'])->first();
        $this->assertSame(5, (int) $cases->events);
        $this->assertSame(2, (int) $cases->users);
        $this->assertSame('', $cases->plan_code);
        $this->assertSame(1, (int) DB::table('feature_usage_daily')->where('feature', 'clients')->value('users'));
        $this->assertSame(0, DB::table('feature_usage_users')->where('user_id', $client->id)->count());
        // The client was still active today.
        $this->assertSame(1, DB::table('user_activity_days')->where('user_id', $client->id)->count());
    }

    public function test_failed_requests_guests_and_the_admin_console_are_not_counted_as_features(): void
    {
        $this->getJson('/api/v1/config')->assertOk();
        $admin = $this->adminWith(['analytics.view']);
        $this->asAdmin($admin)->getJson('/api/v1/admin/analytics/growth')->assertOk();
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/cases/'.fake()->uuid())->assertNotFound();
        $this->flush();

        $this->assertSame(0, DB::table('feature_usage_users')->count());
        $this->assertSame(0, DB::table('user_activity_days')->where('user_id', $admin->id)->count());
        $this->assertSame(1, DB::table('user_activity_days')->where('user_id', $advocate->id)->count());
    }

    public function test_no_content_or_record_ids_are_stored(): void
    {
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['title' => 'Secret matter of Sharma']);
        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->getJson('/api/v1/search?q=Sharma')->assertOk();
        $this->withHeaders($headers)->getJson('/api/v1/cases/'.$case->uuid)->assertOk();
        $this->flush();

        $this->assertSame(['id', 'user_id', 'date', 'platform', 'created_at'], Schema::getColumnListing('user_activity_days'));
        $this->assertSame(['id', 'date', 'feature', 'user_id', 'role', 'plan_code', 'events', 'created_at', 'updated_at'], Schema::getColumnListing('feature_usage_users'));
        $this->assertSame(['id', 'date', 'feature', 'role', 'plan_code', 'events', 'users', 'created_at', 'updated_at'], Schema::getColumnListing('feature_usage_daily'));
        foreach (['user_activity_days', 'feature_usage_users', 'feature_usage_daily'] as $table) {
            $dump = json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString('Sharma', $dump);
            $this->assertStringNotContainsString($case->uuid, $dump);
        }
        $this->assertEqualsCanonicalizing(['search', 'cases'], DB::table('feature_usage_users')->pluck('feature')->all());
    }

    public function test_tracking_adds_no_query_to_a_request(): void
    {
        $advocate = $this->practiceOwner();
        $this->freezeSecond();
        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->getJson('/api/v1/dashboard/advocate')->assertOk(); // warm-up (sanctum, caches)

        config(['legalworkspace.analytics.tracking_enabled' => false]);
        $off = $this->queriesFor(fn () => $this->withHeaders($headers)->getJson('/api/v1/cases')->assertOk());
        config(['legalworkspace.analytics.tracking_enabled' => true]);
        $first = $this->queriesFor(fn () => $this->withHeaders($headers)->getJson('/api/v1/cases')->assertOk());
        $again = $this->queriesFor(fn () => $this->withHeaders($headers)->getJson('/api/v1/cases')->assertOk());

        $this->assertSame($off, $first);
        $this->assertSame($off, $again);
    }

    public function test_rows_older_than_the_retention_period_are_pruned(): void
    {
        config(['legalworkspace.analytics.retention_days' => 400]);
        $advocate = $this->practiceOwner();
        $old = '2025-11-01';   // 406 days before 12 December 2026
        $kept = '2025-11-10';  // 397 days before
        foreach ([$old, $kept] as $date) {
            DB::table('user_activity_days')->insert(['user_id' => $advocate->id, 'date' => $date, 'platform' => 'web', 'created_at' => now()]);
            DB::table('feature_usage_users')->insert(['date' => $date, 'feature' => 'cases', 'user_id' => $advocate->id, 'role' => 'advocate', 'plan_code' => '', 'events' => 2]);
            DB::table('feature_usage_daily')->insert(['date' => $date, 'feature' => 'cases', 'role' => 'advocate', 'plan_code' => '', 'events' => 2, 'users' => 1]);
        }

        $this->artisan('legalworkspace:prune-usage-analytics')->assertSuccessful();

        foreach (['user_activity_days', 'feature_usage_users', 'feature_usage_daily'] as $table) {
            $this->assertSame([$kept], DB::table($table)->pluck('date')->map(fn ($d) => substr((string) $d, 0, 10))->all(), $table);
        }
    }

    public function test_flush_command_writes_the_buffer(): void
    {
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/cases')->assertOk();
        $this->artisan('legalworkspace:flush-usage-analytics')->assertSuccessful();
        $this->assertSame(1, DB::table('user_activity_days')->count());
        $this->assertSame(1, (int) DB::table('feature_usage_daily')->value('events'));
    }

    public function test_route_map_covers_every_feature_and_ignores_polling(): void
    {
        $this->assertSame('court_tracker', FeatureRouteMap::featureFor('api.v1.cases.court.show')?->value);
        $this->assertSame('documents', FeatureRouteMap::featureFor('api.v1.cases.documents.store')?->value);
        $this->assertSame('groups', FeatureRouteMap::featureFor('api.v1.chat.groups.index')?->value);
        $this->assertSame('chat', FeatureRouteMap::featureFor('api.v1.chat.messages.index')?->value);
        $this->assertSame('legal_knowledge', FeatureRouteMap::featureFor('api.v1.ai.library.show')?->value);
        $this->assertSame('search', FeatureRouteMap::featureFor('api.v1.search')?->value);
        $this->assertSame('dashboard_customization', FeatureRouteMap::featureFor('api.v1.account.preferences.reset')?->value);
        $this->assertNull(FeatureRouteMap::featureFor('api.v1.chat.heartbeat'));
        $this->assertNull(FeatureRouteMap::featureFor('api.v1.chat.unread'));
        $this->assertNull(FeatureRouteMap::featureFor('api.v1.account.notifications.index'));

        // Every mapped prefix names a real route.
        $names = collect(app('router')->getRoutes()->getRoutes())->map(fn ($r) => $r->getName())->filter()->values();
        $features = $names->map(fn ($n) => FeatureRouteMap::featureFor($n)?->value)->filter()->unique()->values()->all();
        foreach (['cases', 'clients', 'hearings', 'documents', 'ai_assistant', 'legal_knowledge', 'court_tracker', 'chat', 'groups', 'community', 'network', 'case_referrals', 'finance', 'search'] as $feature) {
            $this->assertContains($feature, $features, $feature);
        }
    }
}

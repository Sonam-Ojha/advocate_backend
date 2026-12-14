<?php

namespace Tests\Feature\Courts;

use App\Enums\CourtProviderKey;
use App\Models\CourtDataProvider;
use App\Models\CourtRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AuthTestHelpers;
use Tests\Support\BillingTestHelpers;
use Tests\Support\CourtTestHelpers;
use Tests\Support\HearingTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 12: court data providers — Super Admin settings, the write-only key, connection tests and the authorized API connector. */
class CourtProviderTest extends TestCase
{
    use AuthTestHelpers, BillingTestHelpers, CourtTestHelpers, HearingTestHelpers, PracticeTestHelpers, RefreshDatabase;

    private const CNR = 'DLHC010012342024';

    private const KEY = 'court-secret-key-ABCDEF123456';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        $this->freezeNow();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_only_a_super_admin_manages_court_providers(): void
    {
        $advocate = $this->practiceOwner();
        foreach (['providers', 'overview', 'settings', 'directory', 'reporters', 'updates'] as $path) {
            $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/admin/courts/{$path}")->assertStatus(403);
        }
        $this->withHeaders($this->bearer($advocate))->patchJson('/api/v1/admin/courts/providers/mock', ['enabled' => true])->assertStatus(403);
        $this->assertSame(0, CourtDataProvider::query()->count());
    }

    public function test_no_provider_is_enabled_on_a_fresh_installation(): void
    {
        $response = $this->withHeaders($this->bearer($this->superAdmin()))->getJson('/api/v1/admin/courts/providers')->assertOk()
            ->assertJsonPath('data.active', null)
            ->assertJsonCount(2, 'data.providers');

        foreach ($response->json('data.providers') as $provider) {
            $this->assertFalse($provider['enabled'], $provider['key']);
            $this->assertFalse($provider['usable'], $provider['key']);
        }
        $response->assertJsonPath('data.providers.0.key', 'authorized_api')
            ->assertJsonPath('data.providers.0.source', 'official')
            ->assertJsonPath('data.providers.0.configured', false)
            ->assertJsonPath('data.providers.1.key', 'mock')
            ->assertJsonPath('data.providers.1.sandbox', true)
            ->assertJsonPath('data.providers.1.source', 'sandbox');
    }

    public function test_the_api_key_is_write_only_encrypted_and_never_returned(): void
    {
        $admin = $this->superAdmin();
        $headers = $this->bearer($admin);

        $this->withHeaders($headers)->patchJson('/api/v1/admin/courts/providers/authorized_api', ['base_url' => 'http://court-api.test/v1'])
            ->assertStatus(422)->assertJsonValidationErrors('base_url');

        $response = $this->withHeaders($headers)->patchJson('/api/v1/admin/courts/providers/authorized_api', [
            'enabled' => true, 'base_url' => 'https://court-api.test/v1/', 'api_key' => self::KEY, 'timeout_seconds' => 20,
        ])->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.base_url', 'https://court-api.test/v1')
            ->assertJsonPath('data.has_api_key', true)
            ->assertJsonPath('data.api_key_source', 'database')
            ->assertJsonPath('data.usable', true)
            ->assertJsonPath('data.effective_timeout_seconds', 20);
        $this->assertStringNotContainsString(self::KEY, $response->getContent());
        $this->assertArrayNotHasKey('api_key', $response->json('data'));

        $stored = DB::table('court_data_providers')->where('key', 'authorized_api')->value('api_key');
        $this->assertNotSame(self::KEY, $stored);
        $this->assertStringNotContainsString(self::KEY, (string) $stored);

        $list = $this->withHeaders($headers)->getJson('/api/v1/admin/courts/providers')->assertOk()->assertJsonPath('data.active', 'authorized_api');
        $this->assertStringNotContainsString(self::KEY, $list->getContent());

        $this->withHeaders($headers)->patchJson('/api/v1/admin/courts/providers/authorized_api', ['clear_api_key' => true])->assertOk()
            ->assertJsonPath('data.has_api_key', false)->assertJsonPath('data.usable', false);
        $this->withHeaders($headers)->getJson('/api/v1/admin/courts/providers')->assertJsonPath('data.active', null);
    }

    public function test_connection_test_reports_the_result_and_logs_only_a_code(): void
    {
        $admin = $this->superAdmin();
        $this->enableAuthorizedCourtApi();
        Http::fake(['court-api.test/v1/health' => Http::sequence()->push(['ok' => true])->push(['error' => 'bad key'], 401)]);

        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/courts/providers/authorized_api/test')->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.provider.last_test_status', 'ok');
        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/courts/providers/authorized_api/test')->assertOk()
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.error_code', 'unauthorized')
            ->assertJsonPath('data.provider.last_test_error', 'unauthorized');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer test-court-key-123456'));
        $this->assertSame(['succeeded', 'failed'], CourtRequest::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame(['connection_test'], CourtRequest::query()->distinct()->pluck('purpose')->all());

        // Without a URL or key nothing is called at all.
        $this->withHeaders($this->bearer($admin))->patchJson('/api/v1/admin/courts/providers/authorized_api', ['clear_api_key' => true])->assertOk();
        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/courts/providers/authorized_api/test')->assertOk()
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.error_code', 'not_configured');
        Http::assertSentCount(2);

        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/courts/providers/nothing/test')->assertNotFound();
    }

    public function test_the_authorized_api_fills_the_court_record_as_official_data(): void
    {
        $this->enableAuthorizedCourtApi();
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate, [], ['cnr_number' => self::CNR]);
        Http::fake(['court-api.test/v1/cases/'.self::CNR => Http::response([
            'cnr' => self::CNR,
            'status' => 'Pending',
            'stage' => '<b>Final arguments</b>',
            'registration_number' => 'W.P.(C) 1234/2024',
            'court' => 'High Court of Delhi',
            'judge' => 'Court No. 5',
            'first_hearing_date' => '2024-03-01',
            'next_hearing_date' => '2026-12-22',
            'decision_date' => 'not a date',
            'hearings' => [
                ['id' => 'H-1', 'date' => '2026-11-10', 'purpose' => 'Arguments', 'business' => 'Part heard.', 'next_date' => '2026-12-22'],
                ['id' => 'H-0', 'date' => 'bad', 'purpose' => 'Skipped: no valid date'],
            ],
            'orders' => [
                ['id' => 'O-1', 'date' => '2026-11-10', 'title' => 'Order dated 10 November', 'url' => 'https://court-api.test/orders/O-1.pdf'],
                ['id' => 'O-2', 'date' => '2026-11-11', 'title' => 'Order with an unsafe link', 'url' => 'javascript:alert(1)'],
            ],
        ])]);

        $data = $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/court/refresh")->assertOk()
            ->assertJsonPath('data.tracking.source', 'official')
            ->assertJsonPath('data.tracking.provider', 'authorized_api')
            ->assertJsonPath('data.tracking.court_status', 'Pending')
            ->assertJsonPath('data.tracking.stage', 'Final arguments')
            ->assertJsonPath('data.tracking.court_and_judge', 'High Court of Delhi · Court No. 5')
            ->assertJsonPath('data.tracking.next_hearing_date', '2026-12-22')
            ->assertJsonPath('data.tracking.decision_date', null)
            ->assertJsonCount(1, 'data.hearings')
            ->assertJsonCount(2, 'data.orders')
            ->assertJsonPath('data.hearings.0.source', 'official')
            ->assertJsonPath('data.hearings.0.editable', false)
            ->json('data');

        $orders = collect($data['orders'])->keyBy('title');
        $this->assertSame('https://court-api.test/orders/O-1.pdf', $orders['Order dated 10 November']['order_url']);
        $this->assertNull($orders['Order with an unsafe link']['order_url']);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://court-api.test/v1/cases/'.self::CNR
            && $request->hasHeader('Authorization', 'Bearer test-court-key-123456'));
    }

    public function test_provider_failures_become_stable_codes(): void
    {
        $this->enableAuthorizedCourtApi();
        $advocate = $this->practiceOwner();
        $cases = [
            'case_not_found' => fn () => Http::response(['message' => 'no such case'], 404),
            'unauthorized' => fn () => Http::response([], 403),
            'rate_limited' => fn () => Http::response([], 429),
            'provider_error' => fn () => Http::response('upstream down', 503),
            'bad_response' => fn () => Http::response('<html>not json</html>', 200),
            'unreachable' => fn () => throw new ConnectionException('Could not resolve host'),
            'timeout' => fn () => throw new ConnectionException('Operation timed out after 15000 milliseconds'),
        ];

        $n = 0;
        foreach ($cases as $code => $response) {
            $cnr = 'DLHC01001234'.str_pad((string) (2001 + $n++), 4, '0', STR_PAD_LEFT);
            $case = $this->caseOf($advocate, [], ['cnr_number' => $cnr]);
            Http::fake(["court-api.test/v1/cases/{$cnr}" => $response]);

            $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/cases/{$case->uuid}/court/refresh")
                ->assertStatus(502)->assertJsonPath('meta.provider_error', $code);
        }

        $this->assertSame(array_keys($cases), CourtRequest::query()->orderBy('id')->pluck('error_code')->all());
        $this->assertSame(0, DB::table('court_case_trackings')->count());
    }

    public function test_the_sandbox_is_hidden_and_unusable_in_production(): void
    {
        $admin = $this->superAdmin();
        $this->enableCourtProvider(CourtProviderKey::Mock);
        $this->app->detectEnvironment(fn () => 'production');

        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/admin/courts/providers')->assertOk()
            ->assertJsonPath('data.active', null)
            ->assertJsonCount(1, 'data.providers')
            ->assertJsonPath('data.providers.0.key', 'authorized_api');
        $this->withHeaders($this->bearer($admin))->patchJson('/api/v1/admin/courts/providers/mock', ['enabled' => true])->assertNotFound();
    }
}

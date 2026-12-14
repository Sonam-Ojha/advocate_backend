<?php

namespace Tests\Feature\Admin;

use App\Enums\AiProviderKey;
use App\Enums\ComplimentaryType;
use App\Enums\PlatformRole;
use App\Models\AdminAuditLog;
use App\Models\AiConversation;
use App\Models\AiRequest;
use App\Models\AiUsageReservation;
use App\Models\AiUserSetting;
use App\Models\NotificationDelivery;
use App\Models\User;
use App\Services\Ai\AiChat;
use App\Services\Ai\AiEndpointGuard;
use App\Services\Ai\AiUsage;
use App\Services\Billing\ComplimentaryAccessManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminTestHelpers;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 16: AI management additions — concurrency-safe limits, adjustments, complimentary limits, usage, health, SSRF. */
class AiManagementTest extends TestCase
{
    use AdminTestHelpers, AiTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function conversation(User $user): AiConversation
    {
        return AiConversation::query()->create(['user_id' => $user->id, 'title' => 'Test', 'language' => 'en', 'message_count' => 0]);
    }

    /** Runs $fn and returns the API error code it stopped with (or null). */
    private function refusal(callable $fn): ?string
    {
        try {
            $fn();
        } catch (HttpResponseException $e) {
            return $e->getResponse()->getData(true)['code'] ?? 'unknown';
        }

        return null;
    }

    public function test_two_turns_in_flight_cannot_both_take_the_last_request_slot(): void
    {
        $this->useMockAi();
        $this->aiSettings('mock', [], ['daily_request_limit' => 1]);
        $advocate = $this->practiceOwner();
        $chat = app(AiChat::class);

        // Turn A has passed the check and is still waiting for the provider (no ai_requests row yet).
        $first = $chat->prepare($advocate, $this->conversation($advocate), 'First question');
        $this->assertSame(1, AiUsageReservation::query()->count());
        $this->assertSame(0, AiRequest::query()->count());

        // Turn B arrives at the same time: refused, nothing held for it.
        $this->assertSame('ai_limit_reached', $this->refusal(fn () => $chat->prepare($advocate, $this->conversation($advocate), 'Second question')));
        $this->assertSame(1, AiUsageReservation::query()->count());

        // A finishes: its slot becomes a recorded request; B is still refused.
        $chat->run($first);
        $this->assertSame(0, AiUsageReservation::query()->count());
        $this->assertSame(1, AiRequest::query()->where('attempt', 1)->count());
        $this->assertSame('ai_limit_reached', $this->refusal(fn () => $chat->prepare($advocate, $this->conversation($advocate), 'Third')));

        // An abandoned slot (crashed process) stops counting when it expires.
        $this->aiSettings('mock', [], ['daily_request_limit' => 2]);
        $stuck = $chat->prepare($advocate, $this->conversation($advocate), 'Will crash');
        $this->assertSame('ai_limit_reached', $this->refusal(fn () => $chat->prepare($advocate, $this->conversation($advocate), 'Blocked')));
        Carbon::setTestNow(now()->addMinutes(11));
        $this->assertNull($this->refusal(fn () => $chat->run($chat->prepare($advocate, $this->conversation($advocate), 'After expiry'))));
        $this->assertNotNull($stuck->reservation);
    }

    public function test_the_check_and_reservation_run_under_a_per_user_lock(): void
    {
        $this->useMockAi();
        config(['legalworkspace.platform.ai_lock_wait_seconds' => 0]);
        $advocate = $this->practiceOwner();
        $other = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        // Another request of this advocate holds the lock: this one waits, then is refused without storing anything.
        $lock = Cache::lock('legalworkspace:ai-usage:'.$advocate->id, 30);
        $this->assertTrue($lock->get());
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])
            ->assertStatus(429)->assertJsonPath('code', 'ai_busy');
        $this->assertSame(0, AiConversation::query()->count());
        $this->assertSame(0, AiUsageReservation::query()->count());
        // Other advocates are not affected.
        $this->withHeaders($this->bearer($other))->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])->assertCreated();
        $lock->release();

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])->assertCreated();
        $this->assertSame(0, AiUsageReservation::query()->count());
    }

    public function test_adjustments_raise_todays_limit_notify_the_advocate_and_can_be_withdrawn(): void
    {
        $this->useMockAi();
        $this->aiSettings('mock', [], ['daily_request_limit' => 1, 'monthly_token_limit' => 1000]);
        $admin = $this->ownerAdmin();
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'One'])->assertCreated();
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Two'])
            ->assertStatus(429)->assertJsonPath('code', 'ai_limit_reached');

        $url = "/api/v1/admin/ai/users/{$advocate->uuid}/adjustments";
        $this->asAdmin($admin)->postJson($url, ['period' => 'day', 'reason' => 'Court deadline'])->assertUnprocessable()->assertJsonValidationErrors('extra_requests');
        $this->asAdmin($admin)->postJson($url, ['period' => 'week', 'extra_requests' => 2, 'reason' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['period', 'reason']);
        $adjustment = $this->asAdmin($admin)->postJson($url, ['period' => 'day', 'extra_requests' => 2, 'extra_tokens' => 500, 'reason' => 'Court deadline'])
            ->assertCreated()->assertJsonPath('data.in_force', true)->assertJsonPath('data.period_key', '2026-12-12')->json('data.uuid');

        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/usage')->assertOk()
            ->assertJsonPath('data.daily.request_limit', 3)->assertJsonPath('data.daily.extra_requests', 2)
            ->assertJsonPath('data.daily.requests', 1)->assertJsonPath('data.daily.remaining_requests', 2)
            ->assertJsonPath('data.daily.token_limit', null)->assertJsonPath('data.monthly.token_limit', 1000)
            ->assertJsonPath('data.in_progress', 0);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Two'])->assertCreated();

        $this->assertSame(1, NotificationDelivery::query()->where('user_id', $advocate->id)->where('kind', 'ai_usage.extra_day')->where('channel', 'in_app')->count());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'ai.adjustment_added')->where('target_uuid', $adjustment)->count());

        // Usage history: counts per day, the adjustment, never message text.
        $history = $this->asAdmin($admin)->getJson("/api/v1/admin/ai/users/{$advocate->uuid}/usage?from=2026-12-10&to=2026-12-12")->assertOk()
            ->assertJsonPath('data.by_day.2', ['date' => '2026-12-12', 'requests' => 2, 'attempts' => 2, 'failed' => 0, 'total_tokens' => AiRequest::query()->sum('total_tokens')])
            ->assertJsonPath('data.adjustments.0.uuid', $adjustment)->assertJsonPath('data.current.daily.request_limit', 3);
        $this->assertStringNotContainsString('One', $history->getContent());
        $this->assertStringNotContainsString('"id"', $history->getContent());

        // Withdrawn: the limit is back to 1 (already used twice today).
        $this->asAdmin($admin)->postJson("/api/v1/admin/ai/adjustments/{$adjustment}/cancel", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->asAdmin($admin)->postJson("/api/v1/admin/ai/adjustments/{$adjustment}/cancel", ['reason' => 'Added by mistake'])->assertOk()
            ->assertJsonPath('data.in_force', false)->assertJsonPath('data.cancel_reason', 'Added by mistake');
        $this->asAdmin($admin)->postJson("/api/v1/admin/ai/adjustments/{$adjustment}/cancel", ['reason' => 'Twice'])->assertNotFound();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/usage')->assertJsonPath('data.daily.request_limit', 1)
            ->assertJsonPath('data.daily.remaining_requests', 0);

        // A day adjustment does not carry over to tomorrow.
        $this->asAdmin($admin)->postJson($url, ['period' => 'day', 'extra_requests' => 5, 'reason' => 'One day only'])->assertCreated();
        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->assertSame(1, app(AiUsage::class)->limits($advocate)['daily_request_limit']);

        // Only advocates; uuid of another kind of account → 404.
        $client = $this->makeUser(PlatformRole::Client);
        $this->asAdmin($admin)->postJson("/api/v1/admin/ai/users/{$client->uuid}/adjustments", ['period' => 'day', 'extra_requests' => 1, 'reason' => 'Nope'])->assertNotFound();
        $this->asAdmin($admin)->getJson("/api/v1/admin/ai/users/{$client->uuid}/usage")->assertNotFound();
    }

    public function test_complimentary_users_get_the_complimentary_limits_and_a_personal_override_still_wins(): void
    {
        $this->useMockAi();
        $this->aiSettings('mock', [], ['daily_request_limit' => 10, 'monthly_request_limit' => 100]);
        $admin = $this->ownerAdmin();
        $complimentary = $this->practiceOwner();
        $regular = $this->practiceOwner();
        app(ComplimentaryAccessManager::class)->grant($complimentary, ComplimentaryType::Lifetime, null, 'Advisor', $admin);

        $this->asAdmin($admin)->getJson('/api/v1/admin/ai/complimentary-limits')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.saved', false)->assertJsonPath('data.platform_defaults.daily_request_limit', 10);

        $limits = ['enabled' => true, 'daily_request_limit' => 50, 'monthly_request_limit' => null, 'daily_token_limit' => null, 'monthly_token_limit' => null];
        $this->asAdmin($admin, reauth: false)->putJson('/api/v1/admin/ai/complimentary-limits', $limits)->assertForbidden()->assertJsonPath('code', 'reauth_required');
        $this->asAdmin($admin)->putJson('/api/v1/admin/ai/complimentary-limits', ['enabled' => true])->assertUnprocessable();
        $this->asAdmin($admin)->putJson('/api/v1/admin/ai/complimentary-limits', $limits)->assertOk()
            ->assertJsonPath('data.enabled', true)->assertJsonPath('data.daily_request_limit', 50)->assertJsonPath('data.monthly_request_limit', null);
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'ai.complimentary_limits')->count());

        $usage = app(AiUsage::class);
        $this->assertSame(50, $usage->limits($complimentary)['daily_request_limit']);
        $this->assertNull($usage->limits($complimentary)['monthly_request_limit']);
        $this->assertSame(10, $usage->limits($regular)['daily_request_limit']);
        $this->assertSame(100, $usage->limits($regular)['monthly_request_limit']);

        AiUserSetting::query()->create(['user_id' => $complimentary->id, 'daily_request_limit' => 3]);
        $this->assertSame(3, $usage->limits($complimentary)['daily_request_limit']);

        $limits['enabled'] = false;
        $this->asAdmin($admin)->putJson('/api/v1/admin/ai/complimentary-limits', $limits)->assertOk();
        $this->assertSame(100, $usage->limits($complimentary)['monthly_request_limit']);
    }

    public function test_provider_health_reports_calls_failures_by_code_latency_and_last_error(): void
    {
        $this->useMockAi();
        $admin = $this->ownerAdmin();
        $user = $this->practiceOwner();
        $call = fn (string $provider, string $status, ?string $code, int $latency, string $at) => AiRequest::query()->create([
            'user_id' => $user->id, 'purpose' => AiRequest::PURPOSE_CHAT, 'provider' => $provider, 'model' => 'm', 'attempt' => 1,
            'status' => $status, 'error_code' => $code, 'latency_ms' => $latency, 'input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0,
            'created_at' => Carbon::parse($at),
        ]);
        $call('mock', 'succeeded', null, 100, '2026-12-11 08:00');
        $call('mock', 'succeeded', null, 300, '2026-12-11 09:00');
        $call('mock', 'failed', 'timeout', 5000, '2026-12-11 10:00');
        $call('mock', 'failed', 'rate_limited', 50, '2026-12-12 07:00');
        $call('mock', 'failed', 'timeout', 5000, '2026-11-01 10:00'); // outside the range

        $health = $this->asAdmin($admin)->getJson('/api/v1/admin/ai/health?from=2026-12-05&to=2026-12-12')->assertOk();
        $mock = collect($health->json('data.providers'))->firstWhere('provider', 'mock');
        $this->assertSame(4, $mock['calls']);
        $this->assertSame(2, $mock['failed']);
        $this->assertSame(0.5, $mock['failure_rate']);
        $this->assertSame('failing', $mock['status']);
        $this->assertSame(200, $mock['avg_latency_ms']);
        $this->assertSame('rate_limited', $mock['last_error_code']);
        $this->assertSame('2026-12-12T07:00:00+00:00', $mock['last_error_at']);
        $this->assertEqualsCanonicalizing([['error_code' => 'timeout', 'total' => 1], ['error_code' => 'rate_limited', 'total' => 1]], $mock['errors']);
        $this->assertTrue($mock['in_chain']);
        $this->assertSame('idle', collect($health->json('data.providers'))->firstWhere('provider', 'ollama')['status']);
        $this->assertStringNotContainsString('api_key', $health->getContent());

        $this->asAdmin($admin)->getJson('/api/v1/admin/ai/health?from=2026-12-12&to=2026-12-01')->assertUnprocessable();
    }

    public function test_provider_base_urls_refuse_private_local_and_metadata_addresses(): void
    {
        config(['legalworkspace.ai.providers.ollama.base_url' => 'http://localhost:11434', 'legalworkspace.platform.ai_endpoint_dns_check' => false]);
        $admin = $this->ownerAdmin();
        $patch = fn (string $provider, string $url) => $this->asAdmin($admin)->patchJson("/api/v1/admin/ai/providers/{$provider}", ['base_url' => $url]);

        foreach (['http://169.254.169.254/latest/meta-data', 'http://10.0.0.5:11434', 'http://192.168.1.10', 'http://127.0.0.1:11434',
            'http://[::1]:11434', 'http://[::ffff:127.0.0.1]/', 'http://2130706433/', 'http://100.64.0.1', 'http://metadata.google.internal',
            'http://ollama.localhost:11434', 'http://[fd00::1]/'] as $url) {
            $patch('ollama', $url)->assertUnprocessable()->assertJsonValidationErrors('base_url');
        }
        $patch('openai', 'http://localhost:11434')->assertUnprocessable(); // the Ollama exception is for Ollama only
        $patch('openai', 'https://user:secret@api.example.com/v1')->assertUnprocessable();

        $patch('ollama', 'http://localhost:11434')->assertOk()->assertJsonPath('data.base_url', 'http://localhost:11434');
        $patch('openai', 'https://api.example.com/v1')->assertOk();
        $patch('openai', 'https://8.8.8.8/v1')->assertOk();

        // A host name that resolves to a private address is refused as well.
        config(['legalworkspace.platform.ai_endpoint_dns_check' => true]);
        $this->app->instance(AiEndpointGuard::class, new class extends AiEndpointGuard
        {
            protected function resolve(string $host): array
            {
                return $host === 'internal.example.com' ? ['10.1.2.3'] : ['93.184.216.34'];
            }
        });
        $this->assertSame('private', app(AiEndpointGuard::class)->problem(AiProviderKey::OpenAi, 'https://internal.example.com/v1'));
        $this->assertNull(app(AiEndpointGuard::class)->problem(AiProviderKey::OpenAi, 'https://public.example.com/v1'));
        $patch('openai', 'https://internal.example.com/v1')->assertUnprocessable();
    }

    public function test_permissions_web_only_and_the_user_side_endpoint(): void
    {
        $viewer = $this->adminWith(['ai.view']);
        $support = $this->adminWith('support_admin');
        $advocate = $this->practiceOwner();
        $client = $this->makeUser(PlatformRole::Client);

        $this->asAdmin($viewer)->getJson('/api/v1/admin/ai/health')->assertOk();
        $this->asAdmin($viewer)->getJson("/api/v1/admin/ai/users/{$advocate->uuid}/usage")->assertOk();
        $this->asAdmin($viewer)->putJson('/api/v1/admin/ai/complimentary-limits', ['enabled' => false, 'daily_request_limit' => null,
            'monthly_request_limit' => null, 'daily_token_limit' => null, 'monthly_token_limit' => null])
            ->assertForbidden()->assertJsonPath('meta.permission', 'ai.edit');
        $this->asAdmin($viewer)->postJson("/api/v1/admin/ai/users/{$advocate->uuid}/adjustments", ['period' => 'day', 'extra_requests' => 1, 'reason' => 'Deadline'])
            ->assertForbidden();
        $this->asAdmin($support)->getJson('/api/v1/admin/ai/health')->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/ai/health')->assertForbidden()->assertJsonPath('code', 'admin_web_only');

        // The advocate's own usage (app and web); clients have no AI assistant.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/usage')->assertOk()
            ->assertJsonStructure(['data' => ['daily' => ['requests', 'request_limit', 'remaining_requests', 'resets_at'], 'monthly', 'in_progress', 'timezone']]);
        $this->withHeaders($this->bearer($client))->getJson('/api/v1/ai/usage')->assertForbidden();
    }
}

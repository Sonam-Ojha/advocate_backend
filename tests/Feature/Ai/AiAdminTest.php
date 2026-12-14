<?php

namespace Tests\Feature\Ai;

use App\Enums\PlatformRole;
use App\Models\AiProvider;
use App\Models\AiRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 09: Super Admin provider switching, keys, connection tests and usage reports. */
class AiAdminTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
    }

    public function test_provider_keys_are_encrypted_and_never_returned(): void
    {
        $headers = $this->bearer($this->makeUser(PlatformRole::SuperAdmin));

        $list = $this->withHeaders($headers)->getJson('/api/v1/admin/ai/providers')->assertOk();
        $this->assertSame(['claude', 'openai', 'ollama', 'mock'], array_column($list->json('data.providers'), 'key'));
        $list->assertJsonPath('data.providers.0.has_api_key', false)->assertJsonPath('data.providers.0.default_model', 'claude-opus-5-5');

        $response = $this->withHeaders($headers)->patchJson('/api/v1/admin/ai/providers/openai', [
            'enabled' => true, 'model' => 'test-model', 'api_key' => 'sk-secret-openai-key-123',
            'input_price_per_million' => 1.5, 'output_price_per_million' => 6,
        ])->assertOk()
            ->assertJsonPath('data.has_api_key', true)->assertJsonPath('data.api_key_source', 'database')
            ->assertJsonPath('data.usable', true)->assertJsonPath('data.cost_tracking', 'estimate');
        $this->assertStringNotContainsString('sk-secret-openai-key-123', $response->getContent());
        $this->assertStringNotContainsString('sk-secret', $this->withHeaders($headers)->getJson('/api/v1/admin/ai/providers')->getContent());

        $stored = DB::table('ai_providers')->where('key', 'openai')->value('api_key');
        $this->assertNotSame('sk-secret-openai-key-123', $stored);
        $this->assertSame('sk-secret-openai-key-123', AiProvider::query()->where('key', 'openai')->sole()->api_key);

        // Omitting the key keeps it; clear_api_key removes it.
        $this->withHeaders($headers)->patchJson('/api/v1/admin/ai/providers/openai', ['model' => 'other-model'])->assertJsonPath('data.has_api_key', true);
        $this->withHeaders($headers)->patchJson('/api/v1/admin/ai/providers/openai', ['clear_api_key' => true])
            ->assertJsonPath('data.has_api_key', false)->assertJsonPath('data.usable', false);

        $this->withHeaders($headers)->patchJson('/api/v1/admin/ai/providers/ollama', ['base_url' => 'ftp://x'])->assertUnprocessable();
        $this->withHeaders($headers)->patchJson('/api/v1/admin/ai/providers/nope', ['enabled' => true])->assertNotFound();

        // Public config never carries keys.
        $this->assertStringNotContainsString('sk-secret', $this->getJson('/api/v1/config')->getContent());
    }

    public function test_switching_providers_and_fallbacks(): void
    {
        $headers = $this->bearer($this->makeUser(PlatformRole::SuperAdmin));
        $this->aiProvider('mock');
        $this->aiProvider('ollama', ['model' => 'llama3.2']);

        $payload = [
            'default_provider' => 'ollama', 'fallback_providers' => ['ollama', 'mock'], 'fallback_enabled' => true,
            'daily_request_limit' => 20, 'monthly_request_limit' => null, 'daily_token_limit' => null, 'monthly_token_limit' => 500000,
            'max_output_tokens' => 1500,
        ];
        $this->withHeaders($headers)->putJson('/api/v1/admin/ai/settings', $payload)->assertOk()
            ->assertJsonPath('data.default_provider', 'ollama')
            ->assertJsonPath('data.fallback_providers', ['mock'])
            ->assertJsonPath('data.chain', ['ollama', 'mock'])
            ->assertJsonPath('data.daily_request_limit', 20);

        // Disabling a provider removes it from the chain; switching the default.
        $this->withHeaders($headers)->patchJson('/api/v1/admin/ai/providers/ollama', ['enabled' => false])->assertOk();
        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/settings')->assertJsonPath('data.chain', ['mock']);
        $this->withHeaders($headers)->putJson('/api/v1/admin/ai/settings', [...$payload, 'default_provider' => 'mock', 'fallback_providers' => []])
            ->assertJsonPath('data.chain', ['mock']);
        $this->withHeaders($headers)->putJson('/api/v1/admin/ai/settings', [...$payload, 'default_provider' => 'gemini'])->assertUnprocessable();
    }

    public function test_connection_tests_spend_no_tokens_and_are_recorded(): void
    {
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $headers = $this->bearer($admin);
        $this->aiProvider('ollama', ['model' => 'llama3.2']);
        Http::fake(['localhost:11434/api/tags' => Http::sequence()
            ->push(['models' => [['name' => 'llama3.2:latest']]])
            ->pushStatus(500)]);

        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/providers/ollama/test')->assertOk()
            ->assertJsonPath('data.ok', true)->assertJsonPath('data.provider.last_test_status', 'ok');
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/providers/ollama/test')->assertOk()
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.error_code', 'provider_unavailable');
        $this->withHeaders($headers)->postJson('/api/v1/admin/ai/providers/claude/test')
            ->assertJsonPath('data.ok', false)->assertJsonPath('data.error_code', 'not_configured');

        $this->assertSame(3, AiRequest::query()->where('purpose', 'connection_test')->count());
        $this->assertSame(0, (int) AiRequest::query()->sum('total_tokens'));
    }

    public function test_usage_reports_by_provider_day_and_user_without_text(): void
    {
        $this->aiProvider('mock');
        $this->aiProvider('ollama', ['model' => 'llama3.2']);
        $this->aiSettings('ollama', ['mock']);
        Http::fake(['localhost:11434/*' => Http::sequence()
            ->pushStatus(503)
            ->push(['model' => 'llama3.2', 'message' => ['content' => 'Answer'], 'prompt_eval_count' => 100, 'eval_count' => 50])]);
        $priya = $this->practiceOwner(['name' => 'Priya Sharma']);
        $this->withHeaders($this->bearer($priya))->postJson('/api/v1/ai/conversations', ['content' => 'Confidential question text'])->assertCreated();
        $this->withHeaders($this->bearer($priya))->postJson('/api/v1/ai/conversations', ['content' => 'Second'])->assertCreated();
        $this->practiceOwner(['name' => 'Arun Mehta']);

        $headers = $this->bearer($this->makeUser(PlatformRole::SuperAdmin));
        $summary = $this->withHeaders($headers)->getJson('/api/v1/admin/ai/usage')->assertOk()
            ->assertJsonPath('data.totals.requests', 2)
            ->assertJsonPath('data.totals.attempts', 3)
            ->assertJsonPath('data.totals.fallback_attempts', 1)
            ->assertJsonPath('data.totals.failed', 1)
            ->assertJsonPath('data.totals.users', 1)
            ->assertJsonPath('data.errors.0.error_code', 'provider_unavailable');
        $this->assertCount(30, $summary->json('data.by_day'));
        $ollama = collect($summary->json('data.by_provider'))->firstWhere('provider', 'ollama');
        $this->assertSame([2, 1, 150, 'local'], [$ollama['attempts'], $ollama['succeeded'], $ollama['total_tokens'], $ollama['cost_source']]);

        $users = $this->withHeaders($headers)->getJson('/api/v1/admin/ai/usage/users')->assertOk()
            ->assertJsonPath('data.items.0.user.name', 'Priya Sharma')
            ->assertJsonPath('data.items.0.requests', 2)
            ->assertJsonPath('data.items.1.requests', 0)
            ->assertJsonPath('data.items.0.limits.daily_request_limit', null);
        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/usage/users?search=arun')->assertJsonCount(1, 'data.items');

        foreach ([$summary, $users] as $response) {
            $this->assertStringNotContainsString('Confidential question', $response->getContent());
        }
        $this->withHeaders($headers)->getJson('/api/v1/admin/ai/usage?from=2026-12-10&to=2026-12-01')->assertUnprocessable();
    }
}

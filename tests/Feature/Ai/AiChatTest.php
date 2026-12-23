<?php

namespace Tests\Feature\Ai;

use App\Enums\PlatformRole;
use App\Models\AiConversation;
use App\Models\AiMessage;
use App\Models\AiRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 09: AI chat — history, languages, consent, fallback, limits and access. */
class AiChatTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_status_reports_unavailable_until_a_provider_is_set_up(): void
    {
        $advocate = $this->practiceOwner();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')
            ->assertOk()->assertJsonPath('data.available', false)->assertJsonPath('data.reason', 'not_configured')
            ->assertJsonPath('data.case_data_shared', false);
        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['content' => 'Hello'])
            ->assertStatus(503)->assertJsonPath('code', 'ai_unavailable');
        $this->assertSame(0, AiConversation::query()->count());

        config(['legalworkspace.features.ai_assistant' => false]);
        $this->useMockAi();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertJsonPath('data.reason', 'disabled');
    }

    public function test_conversation_with_history_in_english_and_hindi(): void
    {
        $this->useMockAi();
        $advocate = $this->practiceOwner(['preferred_locale' => 'hi']);
        $headers = $this->bearer($advocate);

        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertJsonPath('data.available', true)
            ->assertJsonPath('data.providers.0.provider', 'mock')->assertJsonPath('data.uses_external_provider', false);

        // No language chosen: the answer follows the question (Hindi here).
        $first = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => '  जमानत क्या होती है?  '])
            ->assertCreated()
            ->assertJsonPath('data.conversation.language', 'auto')
            ->assertJsonPath('data.conversation.title', 'जमानत क्या होती है?')
            ->assertJsonPath('data.conversation.message_count', 2)
            ->assertJsonPath('data.messages.0.role', 'user')
            ->assertJsonPath('data.messages.1.role', 'assistant')
            ->assertJsonPath('data.messages.1.status', 'completed')
            ->assertJsonPath('data.messages.1.provider', 'mock');
        $this->assertStringContainsString('परीक्षण', $first->json('data.messages.1.content'));
        $uuid = $first->json('data.conversation.uuid');

        $this->withHeaders($headers)->patchJson("/api/v1/ai/conversations/{$uuid}", ['language' => 'en'])->assertOk();
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'And in English?'])
            ->assertCreated()->assertJsonPath('data.conversation.message_count', 4);
        $this->assertStringContainsString('sample answer', AiMessage::query()->latest('id')->value('content'));

        $this->withHeaders($headers)->getJson("/api/v1/ai/conversations/{$uuid}")->assertOk()->assertJsonCount(4, 'data.messages');
        $this->withHeaders($headers)->getJson('/api/v1/ai/conversations?search=जमानत')->assertOk()->assertJsonCount(1, 'data.items');

        // Usage: one request per turn, tokens counted, cost unknown for the mock provider.
        $this->assertSame(2, AiRequest::query()->where('user_id', $advocate->id)->where('purpose', 'chat')->count());
        $this->assertNull(AiRequest::query()->value('cost'));
        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertJsonPath('data.usage.daily.requests', 2);

        // Other advocates cannot open it; deleting keeps the usage rows (without text).
        $other = $this->practiceOwner();
        $this->withHeaders($this->bearer($other))->getJson("/api/v1/ai/conversations/{$uuid}")->assertNotFound();
        $this->withHeaders($this->bearer($other))->getJson('/api/v1/ai/conversations')->assertJsonCount(0, 'data.items');
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/ai/conversations/{$uuid}")->assertOk();
        $this->assertSame(0, AiMessage::query()->count());
        $this->assertSame(2, AiRequest::query()->count());
    }

    public function test_by_default_each_answer_follows_the_language_of_its_question(): void
    {
        $this->useMockAi();
        $headers = $this->bearer($this->practiceOwner());

        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertOk()->assertJsonPath('data.languages', ['auto', 'en', 'hi']);

        // An English question gets an English answer ...
        $uuid = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'What is anticipatory bail?'])
            ->assertCreated()
            ->assertJsonPath('data.conversation.language', 'auto')
            ->json('data.conversation.uuid');
        $this->assertStringContainsString('sample answer', AiMessage::query()->latest('id')->value('content'));

        // ... and a Hindi question in the same chat a Hindi one.
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'धारा 376 क्या है?'])->assertCreated();
        $this->assertStringContainsString('परीक्षण', AiMessage::query()->latest('id')->value('content'));

        // A fixed language can be chosen and set back to automatic.
        $this->withHeaders($headers)->patchJson("/api/v1/ai/conversations/{$uuid}", ['language' => 'en'])->assertOk()->assertJsonPath('data.language', 'en');
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'धारा 376 क्या है?'])->assertCreated();
        $this->assertStringContainsString('sample answer', AiMessage::query()->latest('id')->value('content'));
        $this->withHeaders($headers)->patchJson("/api/v1/ai/conversations/{$uuid}", ['language' => 'auto'])->assertOk()->assertJsonPath('data.language', 'auto');
    }

    public function test_history_is_sent_back_to_the_provider(): void
    {
        $this->aiProvider('ollama', ['model' => 'llama3.2']);
        $this->aiSettings('ollama');
        Http::fake(['localhost:11434/api/chat' => Http::sequence()
            ->push(['model' => 'llama3.2', 'message' => ['content' => 'First answer'], 'prompt_eval_count' => 10, 'eval_count' => 3])
            ->push(['model' => 'llama3.2', 'message' => ['content' => 'Second answer'], 'prompt_eval_count' => 20, 'eval_count' => 4])]);
        $headers = $this->bearer($this->practiceOwner());

        $uuid = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'First question', 'language' => 'en'])
            ->assertCreated()->json('data.conversation.uuid');
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Second question'])->assertCreated();

        Http::assertSent(function (Request $r) {
            $roles = array_column($r['messages'], 'role');

            return $roles === ['system', 'user', 'assistant', 'user'] && $r['messages'][2]['content'] === 'First answer'
                && str_contains($r['messages'][0]['content'], 'Always answer in English');
        });
        // Local provider: cost recorded as zero.
        $this->assertSame(['0.000000', 'local'], [AiRequest::query()->latest('id')->value('cost'), AiRequest::query()->latest('id')->value('cost_source')]);
    }

    public function test_external_provider_needs_consent_and_falls_back_on_errors(): void
    {
        $this->aiProvider('openai', ['model' => 'test-model', 'api_key' => 'sk-test-key', 'input_price_per_million' => 2, 'output_price_per_million' => 8]);
        $this->aiProvider('mock');
        $this->aiSettings('openai', ['mock']);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        // Without consent only the local fallback is used.
        $this->withHeaders($headers)->getJson('/api/v1/ai/status')
            ->assertJsonPath('data.available', true)->assertJsonPath('data.uses_external_provider', true)
            ->assertJsonPath('data.external_consent_at', null);
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Q1'])
            ->assertCreated()->assertJsonPath('data.messages.1.provider', 'mock')->assertJsonPath('data.messages.1.used_fallback', true);
        Http::assertNothingSent();

        // After consent: OpenAI first; a 500 falls back to mock, a success costs an estimate.
        $this->withHeaders($headers)->postJson('/api/v1/ai/consent', ['accepted' => false])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/v1/ai/consent', ['accepted' => true])->assertOk()
            ->assertJsonPath('data.available', true);
        Http::fake(['api.openai.com/*' => Http::sequence()
            ->push([], 500)
            ->push(['model' => 'test-model', 'choices' => [['message' => ['content' => 'From OpenAI'], 'finish_reason' => 'stop']], 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500]])]);

        $uuid = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Q2'])
            ->assertCreated()->assertJsonPath('data.messages.1.provider', 'mock')->json('data.conversation.uuid');
        $this->assertSame(['failed', 'provider_unavailable'], [
            AiRequest::query()->where('provider', 'openai')->value('status'),
            AiRequest::query()->where('provider', 'openai')->value('error_code'),
        ]);
        $this->assertSame(2, AiRequest::query()->where('provider', 'mock')->where('attempt', 2)->count() + AiRequest::query()->where('provider', 'mock')->where('attempt', 1)->count());

        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Q3'])
            ->assertCreated()->assertJsonPath('data.messages.1.provider', 'openai')->assertJsonPath('data.messages.1.content', 'From OpenAI');
        $ok = AiRequest::query()->where('provider', 'openai')->where('status', 'succeeded')->sole();
        $this->assertSame(['0.006000', 'estimate', 'USD'], [$ok->cost, $ok->cost_source, $ok->currency]); // 1000×2 + 500×8 per million

        // Three turns = three requests, although four providers calls were made.
        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertJsonPath('data.usage.daily.requests', 3);

        // Withdrawn consent: external provider skipped again.
        $this->withHeaders($headers)->deleteJson('/api/v1/ai/consent')->assertOk()->assertJsonPath('data.external_consent_at', null);
        $this->aiSettings('openai'); // no local fallback left
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Q4'])
            ->assertForbidden()->assertJsonPath('code', 'ai_consent_required');
        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertJsonPath('data.reason', 'consent_required');
    }

    public function test_failure_without_fallback_is_stored_and_refusals_do_not_fall_back(): void
    {
        $this->aiProvider('ollama', ['model' => 'llama3.2']);
        $this->aiProvider('mock');
        $this->aiSettings('ollama', ['mock'], ['fallback_enabled' => false]);
        Http::fake(['localhost:11434/*' => Http::response([], 404)]);
        $headers = $this->bearer($this->practiceOwner());

        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Q'])
            ->assertCreated()
            ->assertJsonPath('data.messages.1.status', 'failed')
            ->assertJsonPath('data.messages.1.error_code', 'model_not_found')
            ->assertJsonPath('data.messages.1.content', null);
        $this->assertSame(0, AiRequest::query()->where('provider', 'mock')->count());
    }

    public function test_daily_and_monthly_limits(): void
    {
        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->aiProvider('mock');
        $this->aiSettings('mock', [], ['daily_request_limit' => 2, 'monthly_request_limit' => 3]);
        $advocate = $this->practiceOwner();
        $headers = $this->bearer($advocate);

        $uuid = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'One'])->json('data.conversation.uuid');
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Two'])->assertCreated();
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Three'])
            ->assertStatus(429)->assertJsonPath('code', 'ai_limit_reached')->assertJsonPath('meta.limit', 'daily_requests');
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'New'])->assertStatus(429);
        $this->assertSame(1, AiConversation::query()->count());

        // Next day (practice timezone): one more until the monthly limit.
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Four'])->assertCreated();
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Five'])
            ->assertStatus(429)->assertJsonPath('meta.limit', 'monthly_requests');

        // A per-user override from the Super Admin lifts it; 0 blocks.
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $this->withHeaders($this->bearer($admin))->putJson("/api/v1/admin/ai/users/{$advocate->uuid}/limits", [
            'daily_request_limit' => 10, 'monthly_request_limit' => 100, 'daily_token_limit' => null, 'monthly_token_limit' => null,
        ])->assertOk()->assertJsonPath('data.limits.monthly_request_limit', 100);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Five'])->assertCreated();

        $this->aiSettings('mock', [], ['daily_token_limit' => 0]);
        $this->withHeaders($this->bearer($advocate))->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Six'])
            ->assertStatus(429)->assertJsonPath('meta.limit', 'daily_tokens');
    }

    public function test_access_and_validation(): void
    {
        $this->useMockAi();
        $client = $this->makeUser(PlatformRole::Client);
        $admin = $this->makeUser(PlatformRole::SuperAdmin);
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($client))->getJson('/api/v1/ai/status')->assertForbidden();
        $this->withHeaders($this->bearer($admin))->getJson('/api/v1/ai/conversations')->assertForbidden();
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/admin/ai/providers')->assertForbidden();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/ai/status')->assertUnauthorized();

        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => '   '])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => str_repeat('a', 8001)])->assertUnprocessable();
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['content' => 'Hi', 'language' => 'fr'])->assertUnprocessable();
        $this->assertContains('ai.assistant.use', $this->withHeaders($headers)->getJson('/api/v1/auth/me')->json('data.permissions'));
    }
}

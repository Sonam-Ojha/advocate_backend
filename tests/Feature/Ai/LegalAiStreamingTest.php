<?php

namespace Tests\Feature\Ai;

use App\Enums\AiProviderKey;
use App\Enums\PlatformRole;
use App\Jobs\IndexDocumentForAi;
use App\Models\AiMessage;
use App\Models\AiRequest;
use App\Models\DocumentChunk;
use App\Models\LegalSource;
use App\Models\LegalSourceSection;
use App\Services\Ai\AiChatRequest;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiProviders;
use App\Services\Ai\Drivers\ClaudeDriver;
use App\Services\Ai\Drivers\OllamaDriver;
use App\Services\Ai\Drivers\OpenAiDriver;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\AiTestHelpers;
use Tests\Support\AuthTestHelpers;
use Tests\Support\LegalAiTestHelpers;
use Tests\Support\PracticeTestHelpers;
use Tests\TestCase;

/** Phase 10: streaming (API and drivers), local embeddings and the reference library administration. */
class LegalAiStreamingTest extends TestCase
{
    use AiTestHelpers, AuthTestHelpers, LegalAiTestHelpers, PracticeTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAuth();
        Http::preventStrayRequests();
    }

    /** @return list<array{event: string, data: array<string, mixed>}> */
    private function events(TestResponse $response): array
    {
        $events = [];
        foreach (preg_split("/\n\n/", trim($response->streamedContent())) ?: [] as $block) {
            if (preg_match('/^event: (\w+)\ndata: (.*)$/s', $block, $m)) {
                $events[] = ['event' => $m[1], 'data' => json_decode($m[2], true)];
            }
        }

        return $events;
    }

    private const STREAM = ['Accept' => 'text/event-stream'];

    public function test_answers_stream_as_server_sent_events(): void
    {
        $this->recordingAi('Section 103 of the BNS punishes murder.');
        $this->importLibrary($this->bnsAct());
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $headers = $this->bearer($advocate);

        $response = $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'content' => 'Which section applies?'], self::STREAM);
        $response->assertOk();
        $this->assertStringStartsWith('text/event-stream', $response->headers->get('Content-Type'));
        $events = $this->events($response);
        $names = array_column($events, 'event');

        $this->assertSame(['start', 'sources'], array_slice($names, 0, 2));
        $this->assertSame('done', end($names));
        // A sentence with a reference is passed on only when it is complete and checked (ReferenceStream).
        $this->assertContains('delta', $names);
        $this->assertSame('Section 103 of the BNS punishes murder.', implode('', array_column(array_column(array_filter($events, fn ($e) => $e['event'] === 'delta'), 'data'), 'text')));
        $this->assertSame('user', $events[0]['data']['user_message']['role']);
        $this->assertSame('case', $events[0]['data']['conversation']['kind']);
        $this->assertSame('case', $events[1]['data']['sources'][0]['type']);
        $done = end($events)['data'];
        $this->assertSame(['completed', 'verified'], [$done['message']['status'], $done['message']['citations'][0]['status']]);
        $this->assertSame(2, $done['conversation']['message_count']);

        // Follow-up turns stream too; refusals before the stream are normal JSON errors.
        $uuid = $done['conversation']['uuid'];
        $this->assertSame('done', last(array_column($this->events($this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'And bail?'], self::STREAM)), 'event')));
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => ''], self::STREAM)
            ->assertUnprocessable()->assertJsonPath('success', false);
        $this->aiSettings('mock', [], ['daily_request_limit' => 2]);
        $this->withHeaders($headers)->postJson("/api/v1/ai/conversations/{$uuid}/messages", ['content' => 'Third?'], self::STREAM)
            ->assertStatus(429)->assertJsonPath('code', 'ai_limit_reached');
    }

    public function test_stream_falls_back_before_text_and_fails_after_text(): void
    {
        $ai = $this->recordingAi('Fallback answer.');
        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'http://localhost:11434']);
        $this->aiSettings('ollama', ['mock']);
        Http::fake(['localhost:11434/api/chat' => Http::response(['error' => 'model not loaded'], 500), 'localhost:11434/api/tags' => Http::response(['models' => []])]);
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);

        $events = $this->events($this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'content' => 'Status?'], self::STREAM));
        $done = end($events)['data']['message'];
        $this->assertSame(['completed', 'mock', true], [$done['status'], $done['provider'], $done['used_fallback']]);
        $this->assertSame(['failed', 'succeeded'], AiRequest::query()->where('purpose', 'case')->orderBy('id')->pluck('status')->all());

        // A provider that fails after sending text ends the turn as failed (no fallback, partial text dropped
        // from the stored message). With the reference rule off (the default) the first piece was already streamed.
        $this->aiSettings('mock');
        $ai->failAfterPieces = 1;
        $events = $this->events($this->withHeaders($this->bearer($advocate))->postJson('/api/v1/ai/conversations', ['kind' => 'case', 'case' => $case->uuid, 'content' => 'Again?'], self::STREAM));
        $this->assertSame(['start', 'sources', 'delta', 'done'], array_column($events, 'event'));
        $this->assertSame(['failed', 'timeout', null], [end($events)['data']['message']['status'], end($events)['data']['message']['error_code'], end($events)['data']['message']['content']]);
        $this->assertNull(AiMessage::query()->latest('id')->value('content'));
    }

    public function test_ollama_openai_and_claude_drivers_stream(): void
    {
        $request = new AiChatRequest('System prompt', [['role' => 'user', 'content' => 'What is a vakalatnama?']], 256);
        $providers = app(AiProviders::class);

        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'http://localhost:11434']);
        $this->aiProvider('openai', ['model' => 'test-model', 'api_key' => 'sk-test-openai-key']);
        Http::fake([
            'localhost:11434/api/chat' => Http::response(implode("\n", [
                json_encode(['model' => 'llama3.2', 'message' => ['content' => 'An '], 'done' => false]),
                json_encode(['model' => 'llama3.2', 'message' => ['content' => 'authority.'], 'done' => false]),
                json_encode(['model' => 'llama3.2', 'message' => ['content' => ''], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 30, 'eval_count' => 4]),
            ])."\n"),
            'api.openai.com/v1/chat/completions' => Http::response(implode("\n\n", [
                'data: '.json_encode(['model' => 'test-model-2026', 'choices' => [['delta' => ['content' => 'A letter ']]]]),
                'data: '.json_encode(['model' => 'test-model-2026', 'choices' => [['delta' => ['content' => 'of authority.'], 'finish_reason' => 'stop']]]),
                'data: '.json_encode(['model' => 'test-model-2026', 'choices' => [], 'usage' => ['prompt_tokens' => 21, 'completion_tokens' => 6]]),
                'data: [DONE]',
            ])."\n\n"),
        ]);

        $pieces = [];
        $result = app(OllamaDriver::class)->stream($request, $providers->settings(AiProviderKey::Ollama), function ($t) use (&$pieces) {
            $pieces[] = $t;
        });
        $this->assertSame([['An ', 'authority.'], 'An authority.', 30, 4], [$pieces, $result->text, $result->inputTokens, $result->outputTokens]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/chat') && $r['stream'] === true);

        $pieces = [];
        $result = app(OpenAiDriver::class)->stream($request, $providers->settings(AiProviderKey::OpenAi), function ($t) use (&$pieces) {
            $pieces[] = $t;
        });
        $this->assertSame([['A letter ', 'of authority.'], 'A letter of authority.', 21, 6, 'test-model-2026'], [$pieces, $result->text, $result->inputTokens, $result->outputTokens, $result->model]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/chat/completions') && $r['stream'] === true && $r['stream_options'] === ['include_usage' => true]);

        $this->aiProvider('claude', ['model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-test-key']);
        $sse = fn (array $events) => implode('', array_map(fn ($e) => 'event: '.$e['type']."\ndata: ".json_encode($e)."\n\n", $events));
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sse([
                ['type' => 'message_start', 'message' => ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 40, 'output_tokens' => 1]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'It authorises ']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'an advocate.']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 9]],
                ['type' => 'message_stop'],
            ])),
            new Response(200, ['Content-Type' => 'text/event-stream'], $sse([
                ['type' => 'message_start', 'message' => ['id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5', 'content' => [], 'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 40, 'output_tokens' => 1]]],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'refusal', 'stop_sequence' => null], 'usage' => ['output_tokens' => 0]],
                ['type' => 'message_stop'],
            ])),
        ]));
        $stack->push(Middleware::history($history));
        $driver = new ClaudeDriver(new GuzzleClient(['handler' => $stack]));

        $pieces = [];
        $result = $driver->stream($request, $providers->settings(AiProviderKey::Claude), function ($t) use (&$pieces) {
            $pieces[] = $t;
        });
        $this->assertSame([['It authorises ', 'an advocate.'], 'It authorises an advocate.', 40, 9, 'end_turn'], [$pieces, $result->text, $result->inputTokens, $result->outputTokens, $result->stopReason]);
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame([true, 'default'], [$body['stream'], $body['fallbacks']]);

        try {
            $driver->stream($request, $providers->settings(AiProviderKey::Claude), fn () => null);
            $this->fail('Expected a refusal');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::REFUSED, $e->errorCode);
        }
    }

    public function test_documents_are_searched_with_local_embeddings_and_keyword_fallback(): void
    {
        $ai = $this->recordingAi();
        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'http://localhost:11434']);
        $embedFails = false;
        Http::fake([
            'localhost:11434/api/tags' => Http::response(['models' => [['name' => 'llama3.2:latest'], ['name' => 'nomic-embed-text:latest']]]),
            'localhost:11434/api/embed' => function (Request $request) use (&$embedFails) {
                if ($embedFails) {
                    return Http::response(['error' => 'down'], 500);
                }

                return Http::response(['embeddings' => array_map(fn (string $text) => [
                    str_contains(strtolower($text), 'arbitration') || str_contains(strtolower($text), 'dispute') ? 1.0 : 0.0,
                    str_contains(strtolower($text), 'rent') ? 1.0 : 0.0,
                    0.1,
                ], $request['input']), 'prompt_eval_count' => 12]);
            },
        ]);
        config(['legalworkspace.ai.embeddings.chunk_characters' => 300, 'legalworkspace.ai.embeddings.chunk_overlap' => 0]);
        $advocate = $this->practiceOwner();
        $case = $this->caseOf($advocate);
        $document = $this->documentWithText($case, $advocate, 'Lease deed',
            str_repeat('The tenant shall pay monthly rent on the fifth day of each month without delay. ', 4)."\n\n"
            .str_repeat('Any arbitration between the parties shall be held at Jaipur before a sole arbitrator. ', 3));

        IndexDocumentForAi::dispatchSync($document->id);
        $chunks = DocumentChunk::query()->where('document_id', $document->id)->get();
        $this->assertGreaterThan(1, $chunks->count());
        $this->assertTrue($chunks->every(fn ($c) => $c->embedding_model === 'nomic-embed-text' && $c->vector() !== null));
        $this->assertSame(['embedding', 'local', 0.0], [AiRequest::query()->value('purpose'), AiRequest::query()->value('cost_source'), (float) AiRequest::query()->value('cost')]);

        $headers = $this->bearer($advocate);
        $this->withHeaders($headers)->getJson('/api/v1/ai/status')->assertJsonPath('data.document_search', 'semantic');
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['kind' => 'document', 'document' => $document->uuid, 'content' => 'How are disputes resolved?'])
            ->assertCreated();
        $first = explode('[Passage 2]', $ai->lastPrompt())[0];
        $this->assertStringContainsString('arbitration', $first, 'the semantic best match comes first');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/embed') && $r['input'] === ['search_query: How are disputes resolved?']);

        // Embeddings down: keyword ranking still finds the passage.
        $embedFails = true;
        $this->withHeaders($headers)->postJson('/api/v1/ai/conversations', ['kind' => 'document', 'document' => $document->uuid, 'content' => 'Where is the arbitration held?'])
            ->assertCreated()->assertJsonPath('data.messages.1.status', 'completed');
        $this->assertStringContainsString('arbitration', explode('[Passage 2]', $ai->lastPrompt())[0]);

    }

    public function test_embeddings_are_never_requested_from_an_external_ollama(): void
    {
        $this->useMockAi();
        $this->aiProvider('ollama', ['model' => 'llama3.2', 'base_url' => 'https://ollama.example.com']);
        $advocate = $this->practiceOwner();
        $document = $this->documentWithText($this->caseOf($advocate), $advocate, 'Notice', 'Legal notice under section 138.');

        IndexDocumentForAi::dispatchSync($document->id);
        $this->assertNull(DocumentChunk::query()->value('embedding'));
        $this->assertSame(1, DocumentChunk::query()->count());
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/status')->assertJsonPath('data.document_search', 'keyword');
        Http::assertNothingSent();
    }

    public function test_super_admin_imports_and_manages_the_reference_library(): void
    {
        $adminUser = $this->makeUser(PlatformRole::SuperAdmin);
        $advocate = $this->practiceOwner();

        $this->withHeaders($this->bearer($advocate))->postJson('/api/v1/admin/ai/library', $this->bnsAct())->assertForbidden();
        $this->withHeaders($this->bearer($adminUser))->postJson('/api/v1/admin/ai/library', [...$this->bnsAct(), 'source_url' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['sources.0.source_url'], 'errors');
        $this->withHeaders($this->bearer($adminUser))->postJson('/api/v1/admin/ai/library', [...$this->bnsAct(), 'sections' => []])
            ->assertUnprocessable()->assertJsonValidationErrors(['sources.0.sections'], 'errors');
        $this->withHeaders($this->bearer($adminUser))->postJson('/api/v1/admin/ai/library', ['kind' => 'judgment', 'title' => 'A v. B', 'source_url' => 'https://example.gov.in/a'])
            ->assertUnprocessable()->assertJsonValidationErrors(['sources.0.citations'], 'errors');

        $this->withHeaders($this->bearer($adminUser))->postJson('/api/v1/admin/ai/library', ['sources' => [
            $this->bnsAct(),
            ['kind' => 'judgment', 'title' => 'Arnesh Kumar v. State of Bihar', 'citations' => ['(2014) 8 SCC 273'], 'court' => 'Supreme Court of India', 'decided_on' => '2014-07-02', 'source_url' => 'https://main.sci.gov.in/judgments'],
        ]])->assertCreated()->assertJsonPath('data.replaced', 0)->assertJsonCount(2, 'data.imported')
            ->assertJsonPath('data.imported.0.sections_count', 2)->assertJsonPath('data.imported.1.year', 2014);

        // Same title replaces; a JSON file works too.
        $file = UploadedFile::fake()->createWithContent('bns.json', json_encode([...$this->bnsAct(), 'sections' => [['number' => '103', 'text' => 'Updated text.']]]));
        $this->withHeaders($this->bearer($adminUser))->post('/api/v1/admin/ai/library', ['file' => $file], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.replaced', 1)->assertJsonPath('data.imported.0.sections_count', 1);
        $bad = UploadedFile::fake()->createWithContent('bad.json', 'not json');
        $this->withHeaders($this->bearer($adminUser))->post('/api/v1/admin/ai/library', ['file' => $bad], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame(2, LegalSource::query()->count());

        $act = LegalSource::query()->where('kind', 'act')->sole();
        $this->withHeaders($this->bearer($adminUser))->getJson('/api/v1/admin/ai/library?kind=act')->assertOk()->assertJsonCount(1, 'data.items');
        $this->withHeaders($this->bearer($adminUser))->getJson('/api/v1/admin/ai/library?search=273')->assertOk()->assertJsonPath('data.items.0.title', 'Arnesh Kumar v. State of Bihar');

        // Advocates read the library (to open verified citations), never change it.
        $this->withHeaders($this->bearer($advocate))->getJson('/api/v1/ai/library')->assertOk()->assertJsonCount(2, 'data.items');
        $this->withHeaders($this->bearer($advocate))->getJson("/api/v1/ai/library/{$act->uuid}?section=103(1)")->assertOk()
            ->assertJsonPath('data.sections.0.text', 'Updated text.')->assertJsonPath('data.aliases', ['भारतीय न्याय संहिता']);
        $this->withHeaders($this->bearer($advocate))->deleteJson("/api/v1/admin/ai/library/{$act->uuid}")->assertForbidden();

        $this->withHeaders($this->bearer($adminUser))->deleteJson("/api/v1/admin/ai/library/{$act->uuid}")->assertOk();
        $this->assertSame(0, LegalSourceSection::query()->count());
        $this->withHeaders($this->bearer($adminUser))->getJson('/api/v1/admin/ai/usage')->assertOk()->assertJsonPath('data.by_purpose', []);
    }
}

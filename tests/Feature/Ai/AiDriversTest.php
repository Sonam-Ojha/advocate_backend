<?php

namespace Tests\Feature\Ai;

use App\Enums\AiProviderKey;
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
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\AiTestHelpers;
use Tests\TestCase;

/** Phase 09: provider drivers behind the common interface, without real network calls. */
class AiDriversTest extends TestCase
{
    use AiTestHelpers, RefreshDatabase;

    private function request(): AiChatRequest
    {
        return new AiChatRequest('System prompt', [['role' => 'user', 'content' => 'What is a vakalatnama?']], 256);
    }

    private function settings(string $key)
    {
        return app(AiProviders::class)->settings(AiProviderKey::from($key));
    }

    public function test_openai_driver_sends_chat_completions_and_reads_usage(): void
    {
        $this->aiProvider('openai', ['model' => 'test-model', 'api_key' => 'sk-test-openai-key']);
        Http::fake(['api.openai.com/v1/chat/completions' => Http::response([
            'model' => 'test-model-2026',
            'choices' => [['message' => ['role' => 'assistant', 'content' => ' An authority letter. '], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 21, 'completion_tokens' => 5],
        ])]);

        $result = app(OpenAiDriver::class)->chat($this->request(), $this->settings('openai'));

        $this->assertSame('An authority letter.', $result->text);
        $this->assertSame([21, 5, 'test-model-2026'], [$result->inputTokens, $result->outputTokens, $result->model]);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sk-test-openai-key')
            && $r['messages'][0] === ['role' => 'system', 'content' => 'System prompt']
            && $r['max_completion_tokens'] === 256);
    }

    public function test_openai_errors_map_to_codes(): void
    {
        $this->aiProvider('openai', ['model' => 'test-model', 'api_key' => 'sk-test-openai-key']);
        $cases = [
            [Http::response([], 401), AiProviderException::AUTHENTICATION_FAILED],
            [Http::response([], 429), AiProviderException::RATE_LIMITED],
            [Http::response([], 503), AiProviderException::PROVIDER_UNAVAILABLE],
            [Http::response(['choices' => [['message' => ['content' => null, 'refusal' => 'No'], 'finish_reason' => 'stop']]]), AiProviderException::REFUSED],
            [fn () => throw new ConnectionException('cURL error 28: Operation timed out'), AiProviderException::TIMEOUT],
        ];
        foreach ($cases as [$response, $code]) {
            Http::swap(new Factory);
            Http::fake(['*' => $response]);
            try {
                app(OpenAiDriver::class)->chat($this->request(), $this->settings('openai'));
                $this->fail('Expected '.$code);
            } catch (AiProviderException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }

        // Without a key the driver refuses before any request.
        $this->aiProvider('openai', ['api_key' => null]);
        Http::swap(new Factory);
        Http::fake();
        try {
            app(OpenAiDriver::class)->chat($this->request(), $this->settings('openai'));
            $this->fail('Expected not_configured');
        } catch (AiProviderException $e) {
            $this->assertSame(AiProviderException::NOT_CONFIGURED, $e->errorCode);
        }
        Http::assertNothingSent();
    }

    public function test_ollama_driver_chat_and_model_check(): void
    {
        $this->aiProvider('ollama', ['model' => 'llama3.2']);
        Http::fake([
            'localhost:11434/api/chat' => Http::response(['model' => 'llama3.2', 'message' => ['content' => 'उत्तर'], 'prompt_eval_count' => 30, 'eval_count' => 12, 'done_reason' => 'stop']),
            'localhost:11434/api/tags' => Http::response(['models' => [['name' => 'llama3.2:latest']]]),
        ]);

        $result = app(OllamaDriver::class)->chat($this->request(), $this->settings('ollama'));
        $this->assertSame(['उत्तर', 30, 12], [$result->text, $result->inputTokens, $result->outputTokens]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/api/chat') && $r['stream'] === false && $r['options']['num_predict'] === 256);

        $this->assertTrue(app(OllamaDriver::class)->test($this->settings('ollama'))->ok);
        $this->aiProvider('ollama', ['model' => 'mistral']);
        $this->assertSame(AiProviderException::MODEL_NOT_FOUND, app(OllamaDriver::class)->test($this->settings('ollama'))->errorCode);
        $this->assertFalse($this->settings('ollama')->isExternal());
        $this->aiProvider('ollama', ['base_url' => 'https://ollama.example.com']);
        $this->assertTrue($this->settings('ollama')->isExternal());
    }

    public function test_claude_driver_uses_the_anthropic_sdk_with_server_side_fallback(): void
    {
        $this->aiProvider('claude', ['model' => 'claude-opus-5-5', 'api_key' => 'sk-ant-test-key']);
        $history = [];
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                'content' => [['type' => 'text', 'text' => 'A vakalatnama authorises an advocate.']],
                'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 40, 'output_tokens' => 9],
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
                'content' => [], 'stop_reason' => 'refusal', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 40, 'output_tokens' => 0],
            ])),
            new Response(401, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $driver = new ClaudeDriver(new GuzzleClient(['handler' => $stack]));

        $result = $driver->chat($this->request(), $this->settings('claude'));
        $this->assertSame(['A vakalatnama authorises an advocate.', 40, 9], [$result->text, $result->inputTokens, $result->outputTokens]);

        $sent = $history[0]['request'];
        $body = json_decode((string) $sent->getBody(), true);
        $this->assertSame('Bearer sk-ant-test-key', $sent->getHeaderLine('Authorization'));
        $this->assertStringContainsString(ClaudeDriver::FALLBACK_BETA, $sent->getHeaderLine('anthropic-beta'));
        $this->assertSame(['default', 'claude-opus-5-5', 'System prompt', 256], [$body['fallbacks'], $body['model'], $body['system'], $body['max_tokens']]);

        foreach ([AiProviderException::REFUSED, AiProviderException::AUTHENTICATION_FAILED] as $code) {
            try {
                $driver->chat($this->request(), $this->settings('claude'));
                $this->fail('Expected '.$code);
            } catch (AiProviderException $e) {
                $this->assertSame($code, $e->errorCode);
            }
        }
        $this->assertFalse((new AiProviderException(AiProviderException::REFUSED))->allowsFallback());
    }

    public function test_mock_provider_is_refused_outside_local_and_testing(): void
    {
        $this->aiProvider('mock');
        $this->assertTrue($this->settings('mock')->isUsable());

        $this->app['env'] = 'production';
        $this->assertFalse(AiProviderKey::mockAllowed());
        $this->assertNotContains(AiProviderKey::Mock, AiProviderKey::available());
        $this->assertFalse($this->settings('mock')->isUsable());
        $this->app['env'] = 'testing';
    }
}

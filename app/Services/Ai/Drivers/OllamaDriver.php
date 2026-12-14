<?php

namespace App\Services\Ai\Drivers;

use App\Services\Ai\AiChatRequest;
use App\Services\Ai\AiChatResult;
use App\Services\Ai\AiConnectionResult;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiProviderSettings;
use App\Services\Ai\AiStreamingDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Local Ollama server (`POST {base_url}/api/chat`, no key). Free: the model
 * runs on the owner's machine, so its cost is recorded as zero ("local").
 * Streaming (Phase 10) reads Ollama's newline-delimited JSON.
 */
class OllamaDriver implements AiStreamingDriver
{
    public function chat(AiChatRequest $request, AiProviderSettings $settings): AiChatResult
    {
        $messages = [['role' => 'system', 'content' => $request->system], ...$request->messages];

        try {
            $response = $this->http($settings)->post($settings->url('api/chat'), [
                'model' => $settings->model,
                'messages' => $messages,
                'stream' => false,
                'options' => ['num_predict' => $request->maxOutputTokens],
            ]);
        } catch (ConnectionException $e) {
            throw AiProviderException::fromTransport($e);
        }

        if ($response->failed()) {
            throw AiProviderException::fromStatus($response->status());
        }

        $text = trim((string) $response->json('message.content', ''));
        if ($text === '') {
            throw new AiProviderException(AiProviderException::EMPTY_RESPONSE);
        }

        return new AiChatResult(
            text: $text,
            model: (string) ($response->json('model') ?: $settings->model),
            inputTokens: (int) $response->json('prompt_eval_count', 0),
            outputTokens: (int) $response->json('eval_count', 0),
            stopReason: $response->json('done_reason'),
        );
    }

    public function stream(AiChatRequest $request, AiProviderSettings $settings, callable $onText): AiChatResult
    {
        $messages = [['role' => 'system', 'content' => $request->system], ...$request->messages];

        try {
            $response = $this->http($settings)->withOptions(['stream' => true])->post($settings->url('api/chat'), [
                'model' => $settings->model,
                'messages' => $messages,
                'stream' => true,
                'options' => ['num_predict' => $request->maxOutputTokens],
            ]);
        } catch (ConnectionException $e) {
            throw AiProviderException::fromTransport($e);
        } catch (RequestException $e) {
            throw AiProviderException::fromStatus($e->response->status(), $e);
        }

        if ($response->failed()) {
            throw AiProviderException::fromStatus($response->status());
        }

        $text = '';
        $final = [];
        try {
            LineStream::each($response->toPsrResponse()->getBody(), function (string $line) use (&$text, &$final, $onText) {
                $data = json_decode($line, true);
                if (! is_array($data)) {
                    return;
                }
                if (isset($data['error'])) {
                    throw new AiProviderException(AiProviderException::PROVIDER_ERROR, 'stream error');
                }
                $piece = (string) ($data['message']['content'] ?? '');
                if ($piece !== '') {
                    $text .= $piece;
                    $onText($piece);
                }
                if (($data['done'] ?? false) === true) {
                    $final = $data;
                }
            });
        } catch (AiProviderException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw AiProviderException::fromTransport($e);
        }

        if (trim($text) === '') {
            throw new AiProviderException(AiProviderException::EMPTY_RESPONSE);
        }

        return new AiChatResult(
            text: trim($text),
            model: (string) (($final['model'] ?? null) ?: $settings->model),
            inputTokens: (int) ($final['prompt_eval_count'] ?? 0),
            outputTokens: (int) ($final['eval_count'] ?? 0),
            stopReason: $final['done_reason'] ?? null,
        );
    }

    public function test(AiProviderSettings $settings): AiConnectionResult
    {
        try {
            $response = $this->http($settings)->get($settings->url('api/tags'));
        } catch (AiProviderException $e) {
            return new AiConnectionResult(false, $e->errorCode);
        } catch (ConnectionException $e) {
            return new AiConnectionResult(false, AiProviderException::fromTransport($e)->errorCode);
        }

        if ($response->failed()) {
            return new AiConnectionResult(false, AiProviderException::fromStatus($response->status())->errorCode);
        }

        $wanted = (string) $settings->model;
        foreach ((array) $response->json('models', []) as $model) {
            $name = (string) ($model['name'] ?? '');
            if ($name === $wanted || $name === $wanted.':latest') {
                return new AiConnectionResult(true, null, $name);
            }
        }

        return new AiConnectionResult(false, AiProviderException::MODEL_NOT_FOUND);
    }

    private function http(AiProviderSettings $settings): PendingRequest
    {
        if (! $settings->isConfigured()) {
            throw new AiProviderException(AiProviderException::NOT_CONFIGURED);
        }

        return Http::acceptJson()
            ->asJson()
            ->connectTimeout($settings->connectTimeoutSeconds)
            ->timeout($settings->timeoutSeconds);
    }
}

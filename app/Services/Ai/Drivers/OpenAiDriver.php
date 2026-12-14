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
use Illuminate\Support\Facades\Http;

/**
 * OpenAI Chat Completions API (`POST {base_url}/chat/completions`). A base URL
 * override also allows a compatible gateway the owner operates.
 */
class OpenAiDriver implements AiStreamingDriver
{
    public function chat(AiChatRequest $request, AiProviderSettings $settings): AiChatResult
    {
        $messages = [['role' => 'system', 'content' => $request->system], ...$request->messages];

        try {
            $response = $this->http($settings)->post($settings->url('chat/completions'), [
                'model' => $settings->model,
                'messages' => $messages,
                'max_completion_tokens' => $request->maxOutputTokens,
            ]);
        } catch (ConnectionException $e) {
            throw AiProviderException::fromTransport($e);
        }

        if ($response->failed()) {
            throw AiProviderException::fromStatus($response->status());
        }

        $choice = $response->json('choices.0');
        if (! is_array($choice)) {
            throw new AiProviderException(AiProviderException::EMPTY_RESPONSE);
        }
        if (($choice['finish_reason'] ?? null) === 'content_filter' || ! empty($choice['message']['refusal'] ?? null)) {
            throw new AiProviderException(AiProviderException::REFUSED);
        }

        $text = trim((string) ($choice['message']['content'] ?? ''));
        if ($text === '') {
            throw new AiProviderException(AiProviderException::EMPTY_RESPONSE);
        }

        return new AiChatResult(
            text: $text,
            model: (string) ($response->json('model') ?: $settings->model),
            inputTokens: (int) $response->json('usage.prompt_tokens', 0),
            outputTokens: (int) $response->json('usage.completion_tokens', 0),
            stopReason: $choice['finish_reason'] ?? null,
        );
    }

    /** Server-sent events of the Chat Completions API (usage in the last chunk). */
    public function stream(AiChatRequest $request, AiProviderSettings $settings, callable $onText): AiChatResult
    {
        $messages = [['role' => 'system', 'content' => $request->system], ...$request->messages];

        try {
            $response = $this->http($settings)->withOptions(['stream' => true])->post($settings->url('chat/completions'), [
                'model' => $settings->model,
                'messages' => $messages,
                'max_completion_tokens' => $request->maxOutputTokens,
                'stream' => true,
                'stream_options' => ['include_usage' => true],
            ]);
        } catch (ConnectionException $e) {
            throw AiProviderException::fromTransport($e);
        }

        if ($response->failed()) {
            throw AiProviderException::fromStatus($response->status());
        }

        $text = '';
        $model = null;
        $usage = [];
        $finish = null;
        try {
            LineStream::each($response->toPsrResponse()->getBody(), function (string $line) use (&$text, &$model, &$usage, &$finish, $onText) {
                if (! str_starts_with($line, 'data:')) {
                    return;
                }
                $payload = trim(substr($line, 5));
                if ($payload === '[DONE]') {
                    return;
                }
                $data = json_decode($payload, true);
                if (! is_array($data)) {
                    return;
                }
                if (isset($data['error'])) {
                    throw new AiProviderException(AiProviderException::PROVIDER_ERROR, 'stream error');
                }
                $model = $data['model'] ?? $model;
                if (is_array($data['usage'] ?? null)) {
                    $usage = $data['usage'];
                }
                $choice = $data['choices'][0] ?? null;
                if (! is_array($choice)) {
                    return;
                }
                if (! empty($choice['delta']['refusal'] ?? null) || ($choice['finish_reason'] ?? null) === 'content_filter') {
                    throw new AiProviderException(AiProviderException::REFUSED);
                }
                $finish = $choice['finish_reason'] ?? $finish;
                $piece = (string) ($choice['delta']['content'] ?? '');
                if ($piece !== '') {
                    $text .= $piece;
                    $onText($piece);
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
            model: (string) ($model ?: $settings->model),
            inputTokens: (int) ($usage['prompt_tokens'] ?? 0),
            outputTokens: (int) ($usage['completion_tokens'] ?? 0),
            stopReason: $finish,
        );
    }

    public function test(AiProviderSettings $settings): AiConnectionResult
    {
        try {
            $response = $this->http($settings)->get($settings->url('models/'.rawurlencode((string) $settings->model)));
        } catch (AiProviderException $e) {
            return new AiConnectionResult(false, $e->errorCode);
        } catch (ConnectionException $e) {
            return new AiConnectionResult(false, AiProviderException::fromTransport($e)->errorCode);
        }

        if ($response->failed()) {
            return new AiConnectionResult(false, AiProviderException::fromStatus($response->status())->errorCode);
        }

        return new AiConnectionResult(true, null, (string) ($response->json('id') ?: $settings->model));
    }

    private function http(AiProviderSettings $settings): PendingRequest
    {
        if (! $settings->isConfigured()) {
            throw new AiProviderException(AiProviderException::NOT_CONFIGURED);
        }

        return Http::withToken((string) $settings->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout($settings->connectTimeoutSeconds)
            ->timeout($settings->timeoutSeconds);
    }
}

<?php

namespace App\Services\Ai\Drivers;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Services\Ai\AiChatRequest;
use App\Services\Ai\AiChatResult;
use App\Services\Ai\AiConnectionResult;
use App\Services\Ai\AiProviderException;
use App\Services\Ai\AiProviderSettings;
use App\Services\Ai\AiStreamingDriver;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;
use Throwable;

/**
 * Claude through the official Anthropic PHP SDK (Messages API). The key is
 * always passed explicitly, so the SDK never falls back to ambient
 * credentials on the server. With `refusal_fallback` on, requests use the
 * Messages beta with server-side fallback ("default"): a model that declines
 * for policy reasons is retried on Anthropic's default fallback model;
 * models without fallback support run alone. Streaming (Phase 10) uses the
 * SDK's createStream() and its typed events.
 */
class ClaudeDriver implements AiStreamingDriver
{
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** @param  ClientInterface|null  $transport  PSR-18 client (tests pass a mock) */
    public function __construct(private readonly ?ClientInterface $transport = null) {}

    public function chat(AiChatRequest $request, AiProviderSettings $settings): AiChatResult
    {
        $client = $this->client($settings);

        try {
            $message = config('legalworkspace.ai.providers.claude.refusal_fallback')
                ? $client->beta->messages->create(
                    maxTokens: $request->maxOutputTokens,
                    messages: $request->messages,
                    model: (string) $settings->model,
                    system: $request->system,
                    fallbacks: 'default',
                    betas: [self::FALLBACK_BETA],
                )
                : $client->messages->create(
                    maxTokens: $request->maxOutputTokens,
                    messages: $request->messages,
                    model: (string) $settings->model,
                    system: $request->system,
                );
        } catch (Throwable $e) {
            throw $this->translate($e);
        }

        if ($message->stopReason === 'refusal') {
            throw new AiProviderException(AiProviderException::REFUSED);
        }

        $text = '';
        foreach ($message->content as $block) {
            if (($block->type ?? null) === 'text') {
                $text .= $block->text;
            }
        }
        if (trim($text) === '') {
            throw new AiProviderException(AiProviderException::EMPTY_RESPONSE);
        }

        return new AiChatResult(
            text: trim($text),
            model: $message->model,
            inputTokens: (int) $message->usage->inputTokens,
            outputTokens: (int) $message->usage->outputTokens,
            stopReason: $message->stopReason,
        );
    }

    public function stream(AiChatRequest $request, AiProviderSettings $settings, callable $onText): AiChatResult
    {
        $client = $this->client($settings);
        $text = '';
        $model = (string) $settings->model;
        $input = 0;
        $output = 0;
        $stop = null;

        try {
            $stream = config('legalworkspace.ai.providers.claude.refusal_fallback')
                ? $client->beta->messages->createStream(
                    maxTokens: $request->maxOutputTokens,
                    messages: $request->messages,
                    model: (string) $settings->model,
                    system: $request->system,
                    fallbacks: 'default',
                    betas: [self::FALLBACK_BETA],
                )
                : $client->messages->createStream(
                    maxTokens: $request->maxOutputTokens,
                    messages: $request->messages,
                    model: (string) $settings->model,
                    system: $request->system,
                );

            foreach ($stream as $event) {
                switch ($event->type ?? null) {
                    case 'message_start':
                        $model = (string) ($event->message->model ?? $model);
                        $input = (int) ($event->message->usage->inputTokens ?? 0);
                        break;
                    case 'content_block_delta':
                        if (($event->delta->type ?? null) === 'text_delta' && $event->delta->text !== '') {
                            $text .= $event->delta->text;
                            $onText($event->delta->text);
                        }
                        break;
                    case 'message_delta':
                        $stop = $event->delta->stopReason ?? $stop;
                        $output = (int) ($event->usage->outputTokens ?? $output);
                        if (($event->usage->inputTokens ?? null) !== null) {
                            $input = (int) $event->usage->inputTokens;
                        }
                        break;
                }
            }
        } catch (Throwable $e) {
            throw $this->translate($e);
        }

        if ($stop === 'refusal') {
            throw new AiProviderException(AiProviderException::REFUSED);
        }
        if (trim($text) === '') {
            throw new AiProviderException(AiProviderException::EMPTY_RESPONSE);
        }

        return new AiChatResult(trim($text), $model, $input, $output, $stop);
    }

    public function test(AiProviderSettings $settings): AiConnectionResult
    {
        try {
            $info = $this->client($settings)->models->retrieve((string) $settings->model);
        } catch (AiProviderException $e) {
            return new AiConnectionResult(false, $e->errorCode);
        } catch (Throwable $e) {
            return new AiConnectionResult(false, $this->translate($e)->errorCode);
        }

        return new AiConnectionResult(true, null, $info->id);
    }

    private function client(AiProviderSettings $settings): Client
    {
        if (! $settings->isConfigured()) {
            throw new AiProviderException(AiProviderException::NOT_CONFIGURED);
        }

        // The SDK leaves timeouts to the transport.
        $transport = $this->transport ?? new GuzzleClient([
            'timeout' => $settings->timeoutSeconds,
            'connect_timeout' => $settings->connectTimeoutSeconds,
        ]);

        return new Client(
            apiKey: (string) $settings->apiKey,
            baseUrl: rtrim((string) $settings->baseUrl, '/'),
            requestOptions: ['maxRetries' => 1, 'transporter' => $transport, 'timeout' => (float) $settings->timeoutSeconds],
            openTelemetry: false,
        );
    }

    private function translate(Throwable $e): AiProviderException
    {
        return match (true) {
            $e instanceof AiProviderException => $e,
            $e instanceof APIStatusException => AiProviderException::fromStatus((int) $e->status, $e),
            $e instanceof APIConnectionException => AiProviderException::fromTransport($e->getPrevious() ?? $e),
            $e instanceof APIException => new AiProviderException(AiProviderException::PROVIDER_ERROR, 'api error', $e),
            default => new AiProviderException(AiProviderException::PROVIDER_ERROR, 'unexpected error', $e),
        };
    }
}

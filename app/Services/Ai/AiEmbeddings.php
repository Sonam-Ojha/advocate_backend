<?php

namespace App\Services\Ai;

use App\Enums\AiProviderKey;
use App\Models\AiRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Text embeddings for document search (Phase 10), from the Ollama server only
 * (`POST {base_url}/api/embed`, model AI_EMBEDDING_MODEL, default
 * nomic-embed-text). Case documents never leave this machine: an Ollama
 * server that is not local or on a private network is not used. Without
 * embeddings, document search falls back to keyword ranking.
 */
class AiEmbeddings
{
    public function __construct(private readonly AiProviders $providers) {}

    public function model(): string
    {
        return (string) config('legalworkspace.ai.embeddings.model', 'nomic-embed-text');
    }

    /** The Ollama settings embeddings may use, or null (disabled, external, not set up). */
    public function settings(): ?AiProviderSettings
    {
        $settings = $this->providers->settings(AiProviderKey::Ollama);
        if (! $settings->enabled || $settings->isExternal() || $settings->baseUrl === null || $settings->baseUrl === '') {
            return null;
        }

        return $settings;
    }

    /** Whether the embedding model is reachable (checked at most once a minute). */
    public function available(): bool
    {
        $settings = $this->settings();
        if ($settings === null) {
            return false;
        }

        return Cache::remember('ai:embeddings:available:'.md5($settings->baseUrl.'|'.$this->model()), 60, function () use ($settings) {
            try {
                $response = Http::acceptJson()->connectTimeout(3)->timeout(5)->get($settings->url('api/tags'));
            } catch (ConnectionException) {
                return false;
            }
            if ($response->failed()) {
                return false;
            }
            $wanted = $this->model();
            foreach ((array) $response->json('models', []) as $model) {
                $name = (string) ($model['name'] ?? '');
                if ($name === $wanted || $name === $wanted.':latest') {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Vectors for the texts (same order), or null when embeddings are not
     * available or the call failed. Each call is recorded (purpose
     * "embedding", local, cost 0) without the text.
     *
     * @param  list<string>  $texts
     * @param  array{user_id?: ?int, case_id?: ?int, document_id?: ?int, conversation_id?: ?int}  $audit
     * @return list<list<float>>|null
     */
    public function embed(array $texts, array $audit = []): ?array
    {
        $settings = $this->settings();
        if ($settings === null || $texts === []) {
            return null;
        }

        $started = hrtime(true);
        $vectors = null;
        $error = null;
        try {
            $response = Http::acceptJson()->asJson()
                ->connectTimeout($settings->connectTimeoutSeconds)
                ->timeout($settings->timeoutSeconds)
                ->post($settings->url('api/embed'), ['model' => $this->model(), 'input' => array_values($texts)]);
            if ($response->failed()) {
                $error = AiProviderException::fromStatus($response->status())->errorCode;
            } else {
                $list = $response->json('embeddings');
                if (is_array($list) && count($list) === count($texts)) {
                    $vectors = array_map(fn ($v) => array_map('floatval', (array) $v), $list);
                } else {
                    $error = AiProviderException::EMPTY_RESPONSE;
                }
            }
            $tokens = (int) ($response->json('prompt_eval_count') ?? 0);
        } catch (ConnectionException $e) {
            $error = AiProviderException::fromTransport($e)->errorCode;
            $tokens = 0;
        }

        AiRequest::query()->create([
            'user_id' => $audit['user_id'] ?? null,
            'conversation_id' => $audit['conversation_id'] ?? null,
            'case_id' => $audit['case_id'] ?? null,
            'document_id' => $audit['document_id'] ?? null,
            'purpose' => AiRequest::PURPOSE_EMBEDDING,
            'provider' => AiProviderKey::Ollama->value,
            'model' => $this->model(),
            'attempt' => 1,
            'status' => $vectors !== null ? 'succeeded' : 'failed',
            'error_code' => $error,
            'input_tokens' => $tokens,
            'output_tokens' => 0,
            'total_tokens' => $tokens,
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'cost' => 0,
            'cost_source' => 'local',
            'currency' => 'USD',
            'created_at' => now(),
        ]);

        if ($vectors === null) {
            Cache::forget('ai:embeddings:available:'.md5($settings->baseUrl.'|'.$this->model()));
        }

        return $vectors;
    }

    /** @param  list<float>  $a  @param  list<float>  $b */
    public static function cosine(array $a, array $b): float
    {
        $dot = 0.0;
        $na = 0.0;
        $nb = 0.0;
        $n = min(count($a), count($b));
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $na += $a[$i] * $a[$i];
            $nb += $b[$i] * $b[$i];
        }

        return $na > 0 && $nb > 0 ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }
}

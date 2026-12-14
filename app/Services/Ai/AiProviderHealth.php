<?php

namespace App\Services\Ai;

use App\Enums\AiProviderKey;
use App\Models\AiRequest;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Provider health and error monitoring from `ai_requests` (Phase 16, docs/AI_MANAGEMENT.md): per provider over a range,
 * calls, successes, failures by error code, average and slowest latency, last success and last failure. Every purpose
 * counts (chat turns, embeddings, search terms, connection tests). Counts only: no prompt, answer or user.
 */
class AiProviderHealth
{
    /** Failure share at or above which a provider is "failing" / "degraded" (with at least MIN_CALLS calls). */
    public const FAILING = 0.5;

    public const DEGRADED = 0.1;

    public const MIN_CALLS = 3;

    public function __construct(private readonly AiProviders $providers) {}

    /** @return list<array<string, mixed>> */
    public function report(CarbonInterface $from, CarbonInterface $to): array
    {
        $range = fn () => AiRequest::query()->whereBetween('created_at', [$from, $to]);

        $totals = $range()->selectRaw(
            'provider, COUNT(*) as calls, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as succeeded, '
            .'AVG(CASE WHEN status = ? THEN latency_ms END) as avg_latency_ms, MAX(latency_ms) as max_latency_ms, '
            .'MAX(CASE WHEN status = ? THEN created_at END) as last_success_at, MAX(CASE WHEN status <> ? THEN created_at END) as last_error_at',
            ['succeeded', 'succeeded', 'succeeded', 'succeeded'],
        )->groupBy('provider')->get()->keyBy('provider');

        $errors = $range()->where('status', '<>', 'succeeded')
            ->selectRaw("provider, COALESCE(error_code, 'unknown') as code, COUNT(*) as total")
            ->groupBy('provider', 'code')->orderByDesc('total')->get()->groupBy('provider');

        $report = [];
        foreach ($this->providers->rows() as $row) {
            $key = $row->key;
            $settings = $this->providers->settings($key, $row);
            $t = $totals->get($key->value);
            $calls = (int) ($t->calls ?? 0);
            $failed = $calls - (int) ($t->succeeded ?? 0);
            $share = $calls > 0 ? $failed / $calls : 0.0;
            $lastError = $t?->last_error_at !== null
                ? AiRequest::query()->where('provider', $key->value)->where('status', '<>', 'succeeded')
                    ->whereBetween('created_at', [$from, $to])->orderByDesc('created_at')->orderByDesc('id')->value('error_code')
                : null;

            $report[] = [
                'provider' => $key->value,
                'label' => $key->label(),
                'enabled' => (bool) $row->enabled,
                'usable' => $settings->isUsable(),
                'external' => $settings->isExternal(),
                'in_chain' => in_array($key, array_map(fn (AiProviderSettings $s) => $s->key, $this->providers->chain()), true),
                'status' => match (true) {
                    $calls === 0 => 'idle',
                    $calls >= self::MIN_CALLS && $share >= self::FAILING => 'failing',
                    $calls >= self::MIN_CALLS && $share >= self::DEGRADED => 'degraded',
                    default => 'ok',
                },
                'calls' => $calls,
                'succeeded' => $calls - $failed,
                'failed' => $failed,
                'failure_rate' => round($share, 4),
                'avg_latency_ms' => isset($t->avg_latency_ms) ? (int) round((float) $t->avg_latency_ms) : null,
                'max_latency_ms' => isset($t->max_latency_ms) ? (int) $t->max_latency_ms : null,
                'last_success_at' => $this->iso($t->last_success_at ?? null),
                'last_error_at' => $this->iso($t->last_error_at ?? null),
                'last_error_code' => $lastError ?? ($t?->last_error_at !== null ? 'unknown' : null),
                'errors' => ($errors->get($key->value) ?? collect())
                    ->map(fn ($e) => ['error_code' => (string) $e->code, 'total' => (int) $e->total])->values()->all(),
                'last_tested_at' => $row->last_tested_at?->toIso8601String(),
                'last_test_status' => $row->last_test_status,
                'last_test_error' => $row->last_test_error,
            ];
        }

        // Providers that are no longer offered but still have calls in the range.
        foreach ($totals as $provider => $t) {
            if (! in_array($provider, array_column($report, 'provider'), true)) {
                $report[] = [
                    'provider' => $provider, 'label' => AiProviderKey::tryFrom($provider)?->label() ?? $provider, 'enabled' => false,
                    'usable' => false, 'external' => null, 'in_chain' => false, 'status' => 'retired', 'calls' => (int) $t->calls,
                    'succeeded' => (int) $t->succeeded, 'failed' => (int) $t->calls - (int) $t->succeeded,
                    'failure_rate' => $t->calls > 0 ? round(((int) $t->calls - (int) $t->succeeded) / (int) $t->calls, 4) : 0,
                    'avg_latency_ms' => isset($t->avg_latency_ms) ? (int) round((float) $t->avg_latency_ms) : null,
                    'max_latency_ms' => isset($t->max_latency_ms) ? (int) $t->max_latency_ms : null,
                    'last_success_at' => $this->iso($t->last_success_at), 'last_error_at' => $this->iso($t->last_error_at),
                    'last_error_code' => null, 'errors' => [], 'last_tested_at' => null, 'last_test_status' => null, 'last_test_error' => null,
                ];
            }
        }

        return $report;
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->toIso8601String();
    }
}

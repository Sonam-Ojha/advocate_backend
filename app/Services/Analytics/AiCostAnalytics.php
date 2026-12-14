<?php

namespace App\Services\Analytics;

use App\Enums\AiProviderKey;
use App\Models\AiInfrastructureCost;
use App\Models\AiModelPrice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * AI usage and estimated cost (Phase 17, D16, §21; docs/AI_COST_MANAGEMENT.md). From `ai_requests` (one row per provider call,
 * every purpose) and the admin-entered rates (AiCostRates):
 *
 *   token cost   = input tokens × input price / 1,000,000 + output tokens × output price / 1,000,000 (price valid that day;
 *                  exact model first, else the provider default; calls covered by neither a price nor an
 *                  infrastructure estimate are counted as `unpriced_requests`)
 *   infra cost   = Σ over days of (monthly estimate ÷ days in that month), per provider — spread over that provider's calls
 *   estimated    = token cost + infra cost (always labelled "estimated"; minor units of `analytics.currency`)
 *   reported     = Σ ai_requests.cost as recorded with each call (its own currency and `cost_source`), never mixed in
 *
 * Ollama (or any local provider) is never assumed free: without an infrastructure estimate its cost is reported as
 * `not_configured`.
 */
final class AiCostAnalytics
{
    public function __construct(private readonly AiCostRates $rates) {}

    /**
     * @param  array{provider?: ?string, plan?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function report(AnalyticsRange $range, array $filters): array
    {
        $currency = AnalyticsQueries::currency();
        $prices = $this->rates->prices()->where('currency', $currency)->values();
        $infra = $this->rates->infrastructure()->where('currency', $currency)->values();
        $settings = $this->rates->settings();

        $base = function () use ($range, $filters): Builder {
            $q = DB::table('ai_requests')->whereBetween('ai_requests.created_at', [$range->fromUtc(), $range->toUtc()]);
            if (($filters['provider'] ?? null) !== null) {
                $q->where('ai_requests.provider', $filters['provider']);
            }
            if (($filters['plan'] ?? null) !== null) {
                $q->whereIn('ai_requests.user_id', AnalyticsQueries::users(['role' => null, 'plan' => $filters['plan']]));
            }

            return $q;
        };

        $day = $range->localDate('ai_requests.created_at');
        $groups = $base()->selectRaw(
            "{$day} as day, provider, model, COUNT(*) as calls, "
            .'SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as succeeded, '
            .'SUM(CASE WHEN attempt = 1 AND purpose IN (?, ?, ?) THEN 1 ELSE 0 END) as turns, '
            .'SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens',
            ['succeeded', 'chat', 'case', 'document'],
        )->groupByRaw("{$day}, provider, model")->get();

        $byDay = [];
        foreach ($range->dates() as $d) {
            $byDay[$d] = ['date' => $d, 'requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'token_cost_minor' => 0.0, 'infrastructure_minor' => 0.0];
        }
        $providers = [];
        $models = [];
        $unpriced = 0;
        $totals = ['requests' => 0, 'succeeded' => 0, 'turns' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'token_cost' => 0.0];
        foreach ($groups as $g) {
            $date = substr((string) $g->day, 0, 10);
            $price = $this->priceFor($prices, (string) $g->provider, $g->model, $date);
            $cost = $price === null ? 0.0
                : ((int) $g->input_tokens * $price->input_minor_per_million + (int) $g->output_tokens * $price->output_minor_per_million) / 1_000_000;
            // Unpriced = neither a token price nor an infrastructure estimate covers the call (its cost is unknown).
            $unknown = $price === null && $this->infraOn($infra, $date, (string) $g->provider)->isEmpty() ? (int) $g->calls : 0;
            $unpriced += $unknown;
            foreach (['requests' => 'calls', 'succeeded' => 'succeeded', 'turns' => 'turns', 'input_tokens' => 'input_tokens', 'output_tokens' => 'output_tokens'] as $k => $col) {
                $totals[$k] += (int) $g->{$col};
            }
            $totals['token_cost'] += $cost;

            $p = (string) $g->provider;
            $providers[$p] ??= ['provider' => $p, 'label' => AiProviderKey::tryFrom($p)?->label() ?? $p, 'requests' => 0, 'succeeded' => 0,
                'input_tokens' => 0, 'output_tokens' => 0, 'token_cost' => 0.0, 'unpriced_requests' => 0];
            $providers[$p]['requests'] += (int) $g->calls;
            $providers[$p]['succeeded'] += (int) $g->succeeded;
            $providers[$p]['input_tokens'] += (int) $g->input_tokens;
            $providers[$p]['output_tokens'] += (int) $g->output_tokens;
            $providers[$p]['token_cost'] += $cost;
            $providers[$p]['unpriced_requests'] += $unknown;

            $mk = $p.'|'.($g->model ?? '');
            $models[$mk] ??= ['provider' => $p, 'model' => $g->model, 'requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'token_cost' => 0.0, 'priced' => $price !== null];
            $models[$mk]['requests'] += (int) $g->calls;
            $models[$mk]['input_tokens'] += (int) $g->input_tokens;
            $models[$mk]['output_tokens'] += (int) $g->output_tokens;
            $models[$mk]['token_cost'] += $cost;

            if (isset($byDay[$date])) {
                $byDay[$date]['requests'] += (int) $g->calls;
                $byDay[$date]['input_tokens'] += (int) $g->input_tokens;
                $byDay[$date]['output_tokens'] += (int) $g->output_tokens;
                $byDay[$date]['token_cost_minor'] += $cost;
            }
        }

        // Infrastructure: per provider and day, whether or not there were calls that day (the server runs anyway).
        $infraByProvider = [];
        foreach ($range->dates() as $date) {
            foreach ($this->infraOn($infra, $date, $filters['provider'] ?? null) as $row) {
                $daily = $row->monthly_amount_minor / CarbonImmutable::parse($date)->daysInMonth;
                $infraByProvider[$row->provider] = ($infraByProvider[$row->provider] ?? 0.0) + $daily;
                $byDay[$date]['infrastructure_minor'] += $daily;
            }
        }
        foreach ($infraByProvider as $p => $amount) {
            $providers[$p] ??= ['provider' => $p, 'label' => AiProviderKey::tryFrom($p)?->label() ?? $p, 'requests' => 0, 'succeeded' => 0,
                'input_tokens' => 0, 'output_tokens' => 0, 'token_cost' => 0.0, 'unpriced_requests' => 0];
        }

        $infraTotal = array_sum($infraByProvider);
        $estimated = $totals['token_cost'] + $infraTotal;
        $paying = (int) DB::query()->fromSub(AnalyticsQueries::payingUsers($range->toUtc()), 'paying')->count();

        $providerRows = [];
        foreach ($providers as $p => $row) {
            $infraCost = $infraByProvider[$p] ?? 0.0;
            $total = $row['token_cost'] + $infraCost;
            $local = in_array($p, [AiProviderKey::Ollama->value], true);
            $providerRows[] = [
                'provider' => $p,
                'label' => $row['label'],
                'requests' => $row['requests'],
                'succeeded' => $row['succeeded'],
                'failed' => $row['requests'] - $row['succeeded'],
                'input_tokens' => $row['input_tokens'],
                'output_tokens' => $row['output_tokens'],
                'token_cost_minor' => (int) round($row['token_cost']),
                'infrastructure_minor' => (int) round($infraCost),
                'estimated_minor' => (int) round($total),
                'per_request_minor' => $row['requests'] > 0 ? round($total / $row['requests'], 4) : null,
                'unpriced_requests' => $row['unpriced_requests'],
                'cost_status' => match (true) {
                    $total > 0 => 'estimated',
                    $local && $infraCost === 0.0 => 'not_configured',
                    $row['unpriced_requests'] > 0 => 'not_configured',
                    default => 'estimated',
                },
            ];
        }
        usort($providerRows, fn ($a, $b) => $b['requests'] <=> $a['requests']);

        $modelRows = array_map(fn (array $m) => [
            'provider' => $m['provider'], 'model' => $m['model'], 'requests' => $m['requests'], 'input_tokens' => $m['input_tokens'],
            'output_tokens' => $m['output_tokens'], 'token_cost_minor' => (int) round($m['token_cost']), 'priced' => $m['priced'],
        ], array_values($models));
        usort($modelRows, fn ($a, $b) => $b['requests'] <=> $a['requests']);

        $dayRows = array_map(fn (array $d) => [
            'date' => $d['date'], 'requests' => $d['requests'], 'input_tokens' => $d['input_tokens'], 'output_tokens' => $d['output_tokens'],
            'token_cost_minor' => (int) round($d['token_cost_minor']), 'infrastructure_minor' => (int) round($d['infrastructure_minor']),
            'estimated_minor' => (int) round($d['token_cost_minor'] + $d['infrastructure_minor']),
        ], array_values($byDay));

        $months = [];
        foreach ($dayRows as $d) {
            $m = substr($d['date'], 0, 7);
            $months[$m] ??= ['month' => $m, 'requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'token_cost_minor' => 0, 'infrastructure_minor' => 0, 'estimated_minor' => 0];
            foreach (['requests', 'input_tokens', 'output_tokens', 'token_cost_minor', 'infrastructure_minor', 'estimated_minor'] as $k) {
                $months[$m][$k] += $d[$k];
            }
        }

        $daily = $settings['daily_threshold_minor'];
        $monthly = $settings['monthly_threshold_minor'];

        return [
            'range' => $range->payload(),
            'filters' => ['provider' => $filters['provider'] ?? null, 'plan' => $filters['plan'] ?? null],
            'label' => 'estimated',
            'currency' => $currency,
            'totals' => [
                'requests' => $totals['requests'],
                'succeeded' => $totals['succeeded'],
                'failed' => $totals['requests'] - $totals['succeeded'],
                'conversation_turns' => $totals['turns'],
                'input_tokens' => $totals['input_tokens'],
                'output_tokens' => $totals['output_tokens'],
                'unpriced_requests' => $unpriced,
            ],
            'estimated' => [
                'label' => 'estimated',
                'currency' => $currency,
                'token_cost_minor' => (int) round($totals['token_cost']),
                'infrastructure_minor' => (int) round($infraTotal),
                'total_minor' => (int) round($estimated),
                'per_request_minor' => $totals['requests'] > 0 ? round($estimated / $totals['requests'], 4) : null,
                'per_day_minor' => (int) round($estimated / max(1, $range->days())),
                'paying_users' => $paying,
                'per_paying_user_minor' => $paying > 0 ? (int) round($estimated / $paying) : null,
            ],
            'reported' => $this->reported($base),
            'by_provider' => $providerRows,
            'by_model' => $modelRows,
            'by_day' => $dayRows,
            'by_month' => array_values($months),
            'by_plan' => $this->byPlan($base, $prices, $range, $estimated, $infraByProvider, $providers),
            'thresholds' => [
                'daily_threshold_minor' => $daily,
                'monthly_threshold_minor' => $monthly,
                'days_over' => $daily === null ? [] : array_values(array_map(fn ($d) => $d['date'], array_filter($dayRows, fn ($d) => $d['estimated_minor'] > $daily))),
                'months_over' => $monthly === null ? [] : array_values(array_map(fn ($m) => $m['month'], array_filter($months, fn ($m) => $m['estimated_minor'] > $monthly))),
            ],
        ];
    }

    /** @param  Collection<int, AiModelPrice>  $prices */
    private function priceFor(Collection $prices, string $provider, ?string $model, string $date): ?AiModelPrice
    {
        $valid = fn (AiModelPrice $p) => $p->provider === $provider && substr((string) $p->effective_from, 0, 10) <= $date
            && ($p->effective_until === null || substr((string) $p->effective_until, 0, 10) >= $date);

        return ($model !== null ? $prices->first(fn (AiModelPrice $p) => $valid($p) && $p->model === $model) : null)
            ?? $prices->first(fn (AiModelPrice $p) => $valid($p) && $p->model === null);
    }

    /**
     * @param  Collection<int, AiInfrastructureCost>  $infra
     * @return Collection<int, AiInfrastructureCost>
     */
    private function infraOn(Collection $infra, string $date, ?string $provider): Collection
    {
        return $infra->filter(fn (AiInfrastructureCost $c) => ($provider === null || $c->provider === $provider)
            && substr((string) $c->effective_from, 0, 10) <= $date
            && ($c->effective_until === null || substr((string) $c->effective_until, 0, 10) >= $date));
    }

    /**
     * Costs recorded with each call (`ai_requests.cost`, major units of its currency), by currency and source. Shown apart
     * from the estimate and never added to it.
     *
     * @return list<array<string, mixed>>
     */
    private function reported(callable $base): array
    {
        return $base()->whereNotNull('cost')
            ->selectRaw('currency, cost_source, COUNT(*) as requests, SUM(cost) as amount')
            ->groupBy('currency', 'cost_source')->get()
            ->map(fn ($r) => [
                'label' => 'reported',
                'currency' => $r->currency,
                'cost_source' => $r->cost_source,
                'requests' => (int) $r->requests,
                'amount' => round((float) $r->amount, 6),
            ])->values()->all();
    }

    /**
     * Requests, tokens and estimated cost per current paid plan of the caller (no plan = trial, complimentary, free or client).
     * Token cost at the prices valid on the last day of the range; infrastructure shared by each plan's share of the provider's
     * calls.
     *
     * @param  Collection<int, AiModelPrice>  $prices
     * @param  array<string, float>  $infraByProvider
     * @param  array<string, array<string, mixed>>  $providers
     * @return list<array<string, mixed>>
     */
    private function byPlan(callable $base, Collection $prices, AnalyticsRange $range, float $estimated, array $infraByProvider, array $providers): array
    {
        $paid = AnalyticsQueries::paidSubscriptions(DB::query(), $range->toUtc())
            ->select(['subscriptions.user_id', 'subscription_plans.code']);
        $rows = $base()->leftJoinSub($paid, 'paid_plans', 'paid_plans.user_id', '=', 'ai_requests.user_id')
            ->selectRaw('paid_plans.code as plan_code, ai_requests.provider as provider, ai_requests.model as model, COUNT(*) as calls, '
                .'SUM(ai_requests.input_tokens) as input_tokens, SUM(ai_requests.output_tokens) as output_tokens')
            ->groupBy('paid_plans.code', 'ai_requests.provider', 'ai_requests.model')->get();

        $plans = [];
        foreach ($rows as $r) {
            $key = $r->plan_code === null ? '' : (string) $r->plan_code;
            $price = $this->priceFor($prices, (string) $r->provider, $r->model, $range->toDate());
            $tokenCost = $price === null ? 0.0
                : ((int) $r->input_tokens * $price->input_minor_per_million + (int) $r->output_tokens * $price->output_minor_per_million) / 1_000_000;
            $providerCalls = (int) ($providers[$r->provider]['requests'] ?? 0);
            $infraShare = $providerCalls > 0 ? ($infraByProvider[$r->provider] ?? 0.0) * (int) $r->calls / $providerCalls : 0.0;
            $plans[$key] ??= ['plan' => $key === '' ? null : $key, 'requests' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'estimated' => 0.0];
            $plans[$key]['requests'] += (int) $r->calls;
            $plans[$key]['input_tokens'] += (int) $r->input_tokens;
            $plans[$key]['output_tokens'] += (int) $r->output_tokens;
            $plans[$key]['estimated'] += $tokenCost + $infraShare;
        }

        return array_values(array_map(fn (array $p) => [
            'plan' => $p['plan'], 'requests' => $p['requests'], 'input_tokens' => $p['input_tokens'], 'output_tokens' => $p['output_tokens'],
            'estimated_minor' => (int) round($p['estimated']),
        ], $plans));
    }
}

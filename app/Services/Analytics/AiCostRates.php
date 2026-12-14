<?php

namespace App\Services\Analytics;

use App\Models\AiInfrastructureCost;
use App\Models\AiModelPrice;
use App\Models\User;
use App\Services\Admin\AdminAudit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin-entered rates of the AI cost estimate (Phase 17, D16): token prices per provider / model, monthly infrastructure
 * estimates per provider and alert thresholds. Every change is audited (module `ai`). Nothing here buys credits, enables a
 * provider or calls one: these are numbers for the estimate only.
 */
final class AiCostRates
{
    public const SETTING_KEYS = ['daily_threshold_minor', 'monthly_threshold_minor'];

    public function __construct(private readonly AdminAudit $audit) {}

    /** @return Collection<int, AiModelPrice> */
    public function prices(): Collection
    {
        return AiModelPrice::query()->orderBy('provider')->orderBy('model')->orderByDesc('effective_from')->get();
    }

    /** @return Collection<int, AiInfrastructureCost> */
    public function infrastructure(): Collection
    {
        return AiInfrastructureCost::query()->orderBy('provider')->orderByDesc('effective_from')->get();
    }

    /**
     * Adds a price from `effective_from`; the open price of the same provider and model ends the day before.
     *
     * @param  array{provider: string, model?: ?string, input_minor_per_million: int, output_minor_per_million: int, effective_from: string, effective_until?: ?string, notes?: ?string}  $data
     */
    public function addPrice(array $data, User $actor): AiModelPrice
    {
        return DB::transaction(function () use ($data, $actor) {
            $model = ($data['model'] ?? null) === '' ? null : ($data['model'] ?? null);
            $same = AiModelPrice::query()->where('provider', $data['provider'])
                ->when($model === null, fn ($q) => $q->whereNull('model'), fn ($q) => $q->where('model', $model))
                ->lockForUpdate()->get();
            $closed = $this->closePrevious($same, $data['effective_from'], $data['effective_until'] ?? null);
            $price = AiModelPrice::query()->create([
                'provider' => $data['provider'],
                'model' => $model,
                'input_minor_per_million' => (int) $data['input_minor_per_million'],
                'output_minor_per_million' => (int) $data['output_minor_per_million'],
                'currency' => AnalyticsQueries::currency(),
                'effective_from' => $data['effective_from'],
                'effective_until' => $data['effective_until'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);
            $this->audit->record('ai.cost_price_added', 'ai', ['type' => 'ai_model_price', 'uuid' => $price->uuid],
                $closed === null ? null : ['previous' => $closed], $this->pricePayload($price));

            return $price;
        });
    }

    /**
     * @param  array{provider: string, label: string, monthly_amount_minor: int, effective_from: string, effective_until?: ?string, notes?: ?string}  $data
     */
    public function addInfrastructure(array $data, User $actor): AiInfrastructureCost
    {
        return DB::transaction(function () use ($data, $actor) {
            $cost = AiInfrastructureCost::query()->create([
                'provider' => $data['provider'],
                'label' => $data['label'],
                'monthly_amount_minor' => (int) $data['monthly_amount_minor'],
                'currency' => AnalyticsQueries::currency(),
                'effective_from' => $data['effective_from'],
                'effective_until' => $data['effective_until'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);
            $this->audit->record('ai.cost_infrastructure_added', 'ai', ['type' => 'ai_infrastructure_cost', 'uuid' => $cost->uuid],
                null, $this->infrastructurePayload($cost));

            return $cost;
        });
    }

    /** Ends a price or infrastructure estimate on $until (never deleted). */
    public function end(AiModelPrice|AiInfrastructureCost $rate, string $until, ?string $reason): void
    {
        if ($until < (string) $rate->effective_from) {
            throw ValidationException::withMessages(['effective_until' => __('analytics.errors.end_before_start')]);
        }
        $before = $rate instanceof AiModelPrice ? $this->pricePayload($rate) : $this->infrastructurePayload($rate);
        $rate->forceFill(['effective_until' => $until])->save();
        $after = $rate instanceof AiModelPrice ? $this->pricePayload($rate) : $this->infrastructurePayload($rate);
        $this->audit->record($rate instanceof AiModelPrice ? 'ai.cost_price_ended' : 'ai.cost_infrastructure_ended', 'ai',
            ['type' => $rate instanceof AiModelPrice ? 'ai_model_price' : 'ai_infrastructure_cost', 'uuid' => $rate->uuid], $before, $after, $reason);
    }

    /** @return array<string, ?int> */
    public function settings(): array
    {
        $rows = DB::table('ai_cost_settings')->whereIn('key', self::SETTING_KEYS)->pluck('value', 'key');
        $out = [];
        foreach (self::SETTING_KEYS as $key) {
            $value = isset($rows[$key]) ? json_decode((string) $rows[$key], true) : null;
            $out[$key] = is_numeric($value) ? (int) $value : null;
        }

        return $out;
    }

    /** @param  array<string, ?int>  $values */
    public function saveSettings(array $values, User $actor, ?string $reason): array
    {
        $before = $this->settings();
        $now = now();
        foreach (self::SETTING_KEYS as $key) {
            if (array_key_exists($key, $values)) {
                DB::table('ai_cost_settings')->updateOrInsert(['key' => $key], [
                    'value' => json_encode($values[$key]), 'updated_by' => $actor->id, 'updated_at' => $now, 'created_at' => $now,
                ]);
            }
        }
        $after = $this->settings();
        $this->audit->record('ai.cost_settings', 'ai', ['type' => 'ai_cost_settings', 'uuid' => null], $before, $after, $reason);

        return $after;
    }

    /** @return array<string, mixed> */
    public function pricePayload(AiModelPrice $p): array
    {
        return [
            'uuid' => $p->uuid,
            'provider' => $p->provider,
            'model' => $p->model,
            'input_minor_per_million' => $p->input_minor_per_million,
            'output_minor_per_million' => $p->output_minor_per_million,
            'currency' => $p->currency,
            'effective_from' => substr((string) $p->effective_from, 0, 10),
            'effective_until' => $p->effective_until === null ? null : substr((string) $p->effective_until, 0, 10),
            'notes' => $p->notes,
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function infrastructurePayload(AiInfrastructureCost $c): array
    {
        return [
            'uuid' => $c->uuid,
            'provider' => $c->provider,
            'label' => $c->label,
            'monthly_amount_minor' => $c->monthly_amount_minor,
            'currency' => $c->currency,
            'effective_from' => substr((string) $c->effective_from, 0, 10),
            'effective_until' => $c->effective_until === null ? null : substr((string) $c->effective_until, 0, 10),
            'notes' => $c->notes,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }

    /**
     * Closes the open price (no end date) that starts before $from; refuses a new price that overlaps a closed one.
     *
     * @param  Collection<int, AiModelPrice>  $same
     * @return array<string, mixed>|null the closed price
     */
    private function closePrevious(Collection $same, string $from, ?string $until): ?array
    {
        $closed = null;
        foreach ($same as $price) {
            $start = substr((string) $price->effective_from, 0, 10);
            $end = $price->effective_until === null ? null : substr((string) $price->effective_until, 0, 10);
            if ($end === null && $start < $from) {
                $price->forceFill(['effective_until' => CarbonImmutable::parse($from)->subDay()->toDateString()])->save();
                $closed = $this->pricePayload($price);

                continue;
            }
            $overlaps = $start <= ($until ?? '9999-12-31') && ($end ?? '9999-12-31') >= $from;
            if ($overlaps) {
                throw ValidationException::withMessages(['effective_from' => __('analytics.errors.price_overlap')]);
            }
        }

        return $closed;
    }
}

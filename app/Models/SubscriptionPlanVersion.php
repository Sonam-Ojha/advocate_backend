<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\DurationUnit;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The terms of a plan at one point in time (Phase 17 D1): price, discounts, period, features and limits. A subscription
 * points at the version it bought (`subscriptions.plan_version_id`) and access reads this row, so editing a plan never
 * changes what existing subscribers have. Versions are never edited once a subscription points at them and never
 * deleted. Create them only through App\Services\Billing\PlanCatalog / SubscriptionPlan::currentVersion().
 */
#[Hidden(['id', 'subscription_plan_id', 'created_by'])]
class SubscriptionPlanVersion extends Model
{
    use HasUuids;

    /** Columns that make up the terms (compared to decide whether a plan edit needs a new version). */
    public const TERMS = [
        'billing_cycle', 'duration_unit', 'duration_months', 'duration_days', 'price_minor', 'currency', 'discount_percent',
        'discount_minor', 'features', 'limits', 'grace_days',
    ];

    protected $guarded = ['id', 'uuid'];

    /** @return array<int, string> */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'duration_unit' => DurationUnit::class,
            'duration_months' => 'integer',
            'duration_days' => 'integer',
            'price_minor' => 'integer',
            'discount_percent' => 'integer',
            'discount_minor' => 'integer',
            'features' => 'array',
            'limits' => 'array',
            'grace_days' => 'integer',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'subscription_plan_id');
    }

    /** Percent discount plus the fixed discount, never more than the price. */
    public function discountTotalMinor(): int
    {
        return min($this->price_minor, (int) round($this->price_minor * $this->discount_percent / 100) + $this->discount_minor);
    }

    /** Price after the plan discounts, before tax. */
    public function netMinor(): int
    {
        return $this->price_minor - $this->discountTotalMinor();
    }

    public function isFree(): bool
    {
        return $this->netMinor() === 0;
    }

    /** End of one period that starts at $start. */
    public function periodEnd(CarbonInterface $start): CarbonImmutable
    {
        $start = CarbonImmutable::instance($start);

        return $this->duration_unit === DurationUnit::Days
            ? $start->addDays(max(1, (int) $this->duration_days))
            : $start->addMonthsNoOverflow(max(1, (int) $this->duration_months));
    }

    /** Approximate length of one period in days (for comparing plans and proration). */
    public function periodDays(): int
    {
        return $this->duration_unit === DurationUnit::Days ? max(1, (int) $this->duration_days) : max(1, (int) $this->duration_months) * 30;
    }

    /** @return array<int, string> known feature keys only */
    public function featureKeys(): array
    {
        return array_values(array_intersect(PlanFeature::values(), (array) $this->features));
    }

    /** @return array<string, ?int> every known limit; null = no limit */
    public function limitValues(): array
    {
        $limits = [];
        foreach (PlanLimit::values() as $key) {
            $value = $this->limits[$key] ?? null;
            $limits[$key] = $value === null ? null : (int) $value;
        }

        return $limits;
    }

    /** @return array<string, mixed> */
    public function terms(): array
    {
        $terms = [];
        foreach (self::TERMS as $column) {
            $value = $this->getAttribute($column);
            $terms[$column] = $value instanceof \BackedEnum ? $value->value : $value;
        }
        $terms['features'] = array_values((array) $terms['features']);
        sort($terms['features']);
        $terms['limits'] = array_map('intval', array_filter((array) ($terms['limits'] ?? []), fn ($v) => $v !== null));
        ksort($terms['limits']);

        return $terms;
    }
}

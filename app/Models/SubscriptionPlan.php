<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\DurationUnit;
use App\Enums\PlanFeature;
use App\Enums\PlanLimit;
use App\Enums\PlanStatus;
use App\Enums\PlanVisibility;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A subscription plan (Phase 11), created and edited only by the Super
 * Admin: nothing is seeded. Prices are in minor units (paise). Plans are
 * deactivated, never deleted, so existing subscribers and invoices keep
 * their plan.
 *
 * Phase 17 (D1, D2): status / visibility / custom durations / fixed discount /
 * promotion window / trial and grace terms. The columns hold the terms offered
 * now; `currentVersion()` returns (and records) them as a version row, which is
 * what a subscription buys and keeps.
 */
#[Fillable([
    'code', 'name', 'name_hi', 'description', 'description_hi', 'billing_cycle', 'duration_months', 'price_minor',
    'currency', 'discount_percent', 'features', 'limits', 'is_active', 'sort_order',
    'status', 'visibility', 'is_recommended', 'duration_unit', 'duration_days', 'discount_minor', 'promo_label',
    'available_from', 'available_until', 'trial_eligible', 'trial_days', 'grace_days', 'renewal_mode', 'archived_at',
])]
#[Hidden(['id', 'created_by', 'updated_by'])]
class SubscriptionPlan extends Model
{
    use HasUuids;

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
            'duration_months' => 'integer',
            'price_minor' => 'integer',
            'discount_percent' => 'integer',
            'features' => 'array',
            'limits' => 'array',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'status' => PlanStatus::class,
            'visibility' => PlanVisibility::class,
            'is_recommended' => 'boolean',
            'duration_unit' => DurationUnit::class,
            'duration_days' => 'integer',
            'discount_minor' => 'integer',
            'available_from' => 'datetime',
            'available_until' => 'datetime',
            'trial_eligible' => 'boolean',
            'trial_days' => 'integer',
            'grace_days' => 'integer',
            'archived_at' => 'datetime',
        ];
    }

    /** Old code sets only `is_active`; keep `status` in step (and the other way round). */
    protected static function booted(): void
    {
        static::saving(function (self $plan) {
            if ($plan->status === null) {
                $plan->status = $plan->is_active ? PlanStatus::Active : PlanStatus::Inactive;
            } elseif ($plan->isDirty('is_active') && ! $plan->isDirty('status') && $plan->status !== PlanStatus::Archived) {
                $plan->status = $plan->is_active ? PlanStatus::Active : PlanStatus::Inactive;
            }
            $plan->is_active = $plan->status === PlanStatus::Active;
            $plan->visibility ??= PlanVisibility::Public;
            $plan->duration_unit ??= DurationUnit::Months;
            $plan->discount_minor ??= 0;
        });
    }

    /** @return HasMany<SubscriptionPlanVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(SubscriptionPlanVersion::class)->orderByDesc('version');
    }

    /** @return array<string, mixed> the terms the plan offers now, in version-column form */
    public function currentTerms(): array
    {
        return (new SubscriptionPlanVersion($this->termAttributes()))->terms();
    }

    /** @return array<string, mixed> */
    private function termAttributes(): array
    {
        return [
            'billing_cycle' => $this->billing_cycle,
            'duration_unit' => $this->duration_unit ?? DurationUnit::Months,
            'duration_months' => (int) $this->duration_months,
            'duration_days' => $this->duration_days,
            'price_minor' => (int) $this->price_minor,
            'currency' => $this->currency,
            'discount_percent' => (int) $this->discount_percent,
            'discount_minor' => (int) ($this->discount_minor ?? 0),
            'features' => array_values((array) $this->features),
            'limits' => $this->limits,
            'grace_days' => $this->grace_days,
        ];
    }

    /** The current terms as an unsaved version (for reading terms of an older subscription row that has no version). */
    public function unsavedVersion(): SubscriptionPlanVersion
    {
        return (new SubscriptionPlanVersion([...$this->termAttributes(), 'version' => 0]))->setRelation('plan', $this);
    }

    /**
     * The version a purchase, trial or activation made now uses (Phase 17 D1; group B calls this before pricing a
     * checkout). Returns the latest version when its terms are the plan's current terms; otherwise records the
     * current terms: the latest version is updated in place only while nothing points at it, else a new version is
     * created (version + 1), so existing subscribers keep theirs.
     */
    public function currentVersion(?User $actor = null): SubscriptionPlanVersion
    {
        return DB::transaction(function () use ($actor) {
            /** @var SubscriptionPlanVersion|null $latest */
            $latest = SubscriptionPlanVersion::query()->where('subscription_plan_id', $this->id)->orderByDesc('version')->lockForUpdate()->first();
            $terms = $this->termAttributes();
            if ($latest !== null && $latest->terms() === $this->currentTerms()) {
                return $latest->setRelation('plan', $this);
            }
            if ($latest !== null && ! self::versionInUse($latest)) {
                $latest->fill($terms)->save();

                return $latest->setRelation('plan', $this);
            }

            $version = SubscriptionPlanVersion::query()->create([
                ...$terms,
                'subscription_plan_id' => $this->id,
                'version' => ($latest?->version ?? 0) + 1,
                'created_by' => $actor?->id,
            ]);

            return $version->setRelation('plan', $this);
        });
    }

    /** A version some subscription (or, once group B records it, a payment) points at is never changed. */
    public static function versionInUse(SubscriptionPlanVersion $version): bool
    {
        if (Subscription::query()->where('plan_version_id', $version->id)->orWhere('scheduled_plan_version_id', $version->id)->exists()) {
            return true;
        }
        static $paymentsColumn = null;
        $paymentsColumn ??= Schema::hasColumn('payments', 'plan_version_id');

        return $paymentsColumn && DB::table('payments')->where('plan_version_id', $version->id)->exists();
    }

    public function isArchived(): bool
    {
        return $this->status === PlanStatus::Archived;
    }

    /** Active and inside its promotion window (if any). */
    public function isAvailableNow(): bool
    {
        $now = now();

        return $this->status === PlanStatus::Active
            && ($this->available_from === null || $this->available_from->lte($now))
            && ($this->available_until === null || $this->available_until->gt($now));
    }

    /**
     * Advocates whose current subscription is on this plan.
     *
     * @return HasMany<Subscription, $this>
     */
    public function subscribers(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Percent discount plus the fixed discount (Phase 17), never more than the price. */
    public function discountMinor(): int
    {
        return min($this->price_minor, (int) round($this->price_minor * $this->discount_percent / 100) + (int) ($this->discount_minor ?? 0));
    }

    /** Price after the plan discount, before tax. */
    public function netMinor(): int
    {
        return $this->price_minor - $this->discountMinor();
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

    public function localizedName(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'hi' && $this->name_hi ? $this->name_hi : $this->name;
    }

    public function localizedDescription(?string $locale = null): ?string
    {
        return ($locale ?? app()->getLocale()) === 'hi' && $this->description_hi ? $this->description_hi : $this->description;
    }
}

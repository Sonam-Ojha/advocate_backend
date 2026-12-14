<?php

namespace App\Services\Billing;

use App\Enums\BillingAuditType;
use App\Enums\PlanStatus;
use App\Enums\PlanVisibility;
use App\Models\PlanInvitation;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The plan builder (Phase 17 D1, D2; docs/SUBSCRIPTION_MANAGEMENT.md): create, edit (with versions), duplicate, status,
 * archive, invitation-only plans, which plans an advocate sees, whether a plan may be bought and its price quote.
 * Plans are never deleted and never seeded. Group B prices a checkout only through `quote()` on
 * `SubscriptionPlan::currentVersion()` and asks `purchaseRefusal()` first.
 */
class PlanCatalog
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly BillingAuditLog $audit,
        private readonly BillingNotices $notices,
    ) {}

    /** @param  array<string, mixed>  $data */
    public function create(array $data, User $actor): SubscriptionPlan
    {
        $plan = new SubscriptionPlan(['status' => PlanStatus::Draft, 'sort_order' => 0, ...$data]);
        $plan->currency = $this->settings->currency();
        $plan->created_by = $actor->id;
        $plan->updated_by = $actor->id;
        $plan->save();
        $version = $plan->currentVersion($actor);

        $this->audit->record(BillingAuditType::PlanCreated, null, $actor, [
            'plan' => $plan->code, 'price_minor' => $plan->price_minor, 'billing_cycle' => $plan->billing_cycle->value,
            'status' => $plan->status->value, 'version' => $version->version,
        ]);

        return $plan;
    }

    /**
     * Saves an edit. When price, period, features, limits or grace days change and someone holds the current version,
     * a new version is created; subscribers keep the one they bought (rows made before versions are pinned to the
     * terms they had first).
     *
     * @param  array<string, mixed>  $data
     * @return array{plan: SubscriptionPlan, changed: list<string>, version: SubscriptionPlanVersion, new_version: bool}
     */
    public function update(SubscriptionPlan $plan, array $data, User $actor): array
    {
        return DB::transaction(function () use ($plan, $data, $actor) {
            $before = $plan->currentVersion($actor);
            Subscription::query()->where('subscription_plan_id', $plan->id)->whereNull('plan_version_id')
                ->update(['plan_version_id' => $before->id]);

            $plan->fill($data);
            $changed = array_keys($plan->getDirty());
            $plan->updated_by = $actor->id;
            $plan->save();

            $version = $plan->currentVersion($actor);
            $new = $version->id !== $before->id;
            if ($changed !== []) {
                $this->audit->record(BillingAuditType::PlanUpdated, null, $actor, ['plan' => $plan->code, 'changed' => $changed]);
            }
            if ($new) {
                $this->audit->record(BillingAuditType::PlanVersionCreated, null, $actor, [
                    'plan' => $plan->code, 'version' => $version->version, 'previous_version' => $before->version,
                ]);
            }

            return ['plan' => $plan, 'changed' => $changed, 'version' => $version, 'new_version' => $new];
        });
    }

    /** A new draft copy (no subscribers, no invitations, version 1 of the same terms). */
    public function duplicate(SubscriptionPlan $plan, string $code, User $actor): SubscriptionPlan
    {
        $copy = $plan->replicate(['uuid', 'created_by', 'updated_by', 'subscribers_count']);
        $copy->forceFill([
            'code' => $code,
            'status' => PlanStatus::Draft,
            'is_active' => false,
            'is_recommended' => false,
            'archived_at' => null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ])->save();
        $copy->currentVersion($actor);

        $this->audit->record(BillingAuditType::PlanDuplicated, null, $actor, ['plan' => $copy->code, 'from' => $plan->code]);

        return $copy;
    }

    /** active | inactive | draft (draft only while it never was active). Archived plans stay archived. */
    public function setStatus(SubscriptionPlan $plan, PlanStatus $status, User $actor): SubscriptionPlan
    {
        if ($plan->isArchived() || $status === PlanStatus::Archived) {
            throw new SubscriptionTransitionException($plan->status->value, $status->value, 'plan_archived');
        }
        if ($plan->status !== $status) {
            $previous = $plan->status;
            $plan->forceFill(['status' => $status, 'updated_by' => $actor->id])->save();
            $this->audit->record(BillingAuditType::PlanStatusChanged, null, $actor, [
                'plan' => $plan->code, 'from' => $previous->value, 'to' => $status->value,
            ]);
        }

        return $plan;
    }

    /** Hidden everywhere, never offered again; every subscriber keeps their version until it ends. */
    public function archive(SubscriptionPlan $plan, User $actor, string $reason): SubscriptionPlan
    {
        if (! $plan->isArchived()) {
            $previous = $plan->status;
            $plan->forceFill(['status' => PlanStatus::Archived, 'archived_at' => now(), 'is_recommended' => false, 'updated_by' => $actor->id])->save();
            $this->audit->record(BillingAuditType::PlanArchived, null, $actor, [
                'plan' => $plan->code, 'from' => $previous->value, 'reason' => $reason,
            ]);
        }

        return $plan;
    }

    public function invite(SubscriptionPlan $plan, User $advocate, ?CarbonInterface $expiresAt, User $actor): PlanInvitation
    {
        $invitation = PlanInvitation::query()->create([
            'subscription_plan_id' => $plan->id,
            'user_id' => $advocate->id,
            'invited_by' => $actor->id,
            'expires_at' => $expiresAt,
        ]);
        $this->audit->record(BillingAuditType::PlanInvitationCreated, $advocate, $actor, [
            'plan' => $plan->code, 'invitation' => $invitation->uuid, 'expires_at' => $invitation->expires_at?->toIso8601String(),
        ]);
        $this->notices->send($advocate, 'plan_invitation', [
            'plan' => $plan->localizedName($advocate->preferredLocale()),
        ], "plan-invitation:{$invitation->id}");

        return $invitation;
    }

    public function revokeInvitation(PlanInvitation $invitation, User $actor): PlanInvitation
    {
        if ($invitation->revoked_at === null) {
            $invitation->forceFill(['revoked_at' => now(), 'revoked_by' => $actor->id])->save();
            $this->audit->record(BillingAuditType::PlanInvitationRevoked, $invitation->user, $actor, [
                'plan' => $invitation->plan?->code, 'invitation' => $invitation->uuid,
            ]);
        }

        return $invitation;
    }

    /**
     * Plans an advocate is offered now: active, inside the promotion window, public or invited (valid invitation).
     * None while the Super Admin hides plans (free launch `plans_visible` off).
     *
     * @return Collection<int, SubscriptionPlan>
     */
    public function visibleTo(User $user): Collection
    {
        if (! $this->settings->plansVisible()) {
            return new Collection;
        }
        $now = now();

        return SubscriptionPlan::query()
            ->where('status', PlanStatus::Active->value)
            ->where(fn (Builder $q) => $q->whereNull('available_from')->orWhere('available_from', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('available_until')->orWhere('available_until', '>', $now))
            ->where(fn (Builder $q) => $q->where('visibility', PlanVisibility::Public->value)
                ->orWhere(fn (Builder $i) => $i->where('visibility', PlanVisibility::Invitation->value)
                    ->whereExists(fn ($e) => $e->selectRaw('1')->from('plan_invitations')
                        ->whereColumn('plan_invitations.subscription_plan_id', 'subscription_plans.id')
                        ->where('plan_invitations.user_id', $user->id)
                        ->whereNull('plan_invitations.revoked_at')
                        ->where(fn ($x) => $x->whereNull('plan_invitations.expires_at')->orWhere('plan_invitations.expires_at', '>', $now)))))
            ->orderBy('sort_order')->orderBy('price_minor')->get();
    }

    public function hasInvitation(User $user, SubscriptionPlan $plan): bool
    {
        return PlanInvitation::query()->where('user_id', $user->id)->where('subscription_plan_id', $plan->id)->valid()->exists();
    }

    /**
     * Why this advocate may not buy (or take, for a free plan) this plan now, or null. Codes: `purchases_disabled`
     * (free launch setting, also while plans are hidden), `plan_unavailable` (not active, outside its window, hidden or
     * archived), `plan_not_invited` (invitation-only without a valid invitation). Group B's checkout calls this first.
     * `$free` (a price-0 plan, taken without a payment): only needs plans to be visible, not purchases.
     */
    public function purchaseRefusal(User $user, SubscriptionPlan $plan, bool $free = false): ?string
    {
        if ($free ? ! $this->settings->plansVisible() : ! $this->settings->purchasesEnabled()) {
            return $free ? 'plan_unavailable' : 'purchases_disabled';
        }
        if (! $plan->isAvailableNow() || $plan->visibility === PlanVisibility::Hidden) {
            return 'plan_unavailable';
        }
        if ($plan->visibility === PlanVisibility::Invitation && ! $this->hasInvitation($user, $plan)) {
            return 'plan_not_invited';
        }

        return null;
    }

    /**
     * The price of one period of a version (integer minor units). `$creditMinor` is the proration credit
     * (PlanChanges::preview()), `$extraDiscountMinor` a coupon discount (group B). Discounts and credit never take the
     * amount below 0; tax (BillingSettings::taxPercent(), 0 until the owner sets it) is on the amount after them.
     *
     * @return array{base_minor: int, discount_minor: int, extra_discount_minor: int, credit_minor: int, net_minor: int, tax_minor: int, payable_minor: int, currency: string}
     */
    public function quote(SubscriptionPlanVersion $version, int $creditMinor = 0, int $extraDiscountMinor = 0): array
    {
        $base = $version->price_minor;
        $discount = $version->discountTotalMinor();
        $extra = max(0, min($extraDiscountMinor, $base - $discount));
        $credit = max(0, min($creditMinor, $base - $discount - $extra));
        $net = $base - $discount - $extra - $credit;
        $tax = (int) round($net * $this->settings->taxPercent() / 100);

        return [
            'base_minor' => $base,
            'discount_minor' => $discount,
            'extra_discount_minor' => $extra,
            'credit_minor' => $credit,
            'net_minor' => $net,
            'tax_minor' => $tax,
            'payable_minor' => $net + $tax,
            'currency' => $version->currency,
        ];
    }

    /** @return array<string, mixed> */
    public static function presentVersion(SubscriptionPlanVersion $version): array
    {
        return [
            'uuid' => $version->uuid,
            'version' => $version->version,
            'billing_cycle' => $version->billing_cycle->value,
            'duration_unit' => $version->duration_unit->value,
            'duration_months' => $version->duration_months,
            'duration_days' => $version->duration_days,
            'price_minor' => $version->price_minor,
            'discount_percent' => $version->discount_percent,
            'fixed_discount_minor' => $version->discount_minor,
            'net_minor' => $version->netMinor(),
            'currency' => $version->currency,
            'features' => $version->featureKeys(),
            'limits' => $version->limitValues(),
            'grace_days' => $version->grace_days,
            'created_at' => $version->created_at?->toIso8601String(),
        ];
    }
}

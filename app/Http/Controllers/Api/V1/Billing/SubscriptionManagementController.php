<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Http\Controllers\Controller;
use App\Models\PlanInvitation;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Models\SubscriptionPlan;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\PlanCatalog;
use App\Services\Billing\PlanLimits;
use App\Services\Billing\SubscriptionAccess;
use App\Services\Billing\SubscriptionChanges;
use App\Services\Billing\SubscriptionLifecycle;
use App\Services\Billing\Subscriptions;
use App\Services\Billing\Trials;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * An advocate's own subscription management (Phase 17 group A, docs/SUBSCRIPTION_MANAGEMENT.md): usage against limits,
 * plan change preview / schedule, cancellation, a plan trial, free plans, plan invitations and the status history.
 * Outside the `subscription` check (like the Phase 11 billing endpoints): a read-only advocate can see and fix their
 * subscription. Everything is the signed-in advocate's own; usage is counts only.
 */
class SubscriptionManagementController extends Controller
{
    public function __construct(
        private readonly SubscriptionAccess $access,
        private readonly SubscriptionChanges $changes,
        private readonly BillingPresenter $present,
        private readonly PlanCatalog $catalog,
    ) {}

    /** GET /billing/usage — used / limit / remaining per limit key (counts only, no record data). */
    public function usage(Request $request, PlanLimits $limits): JsonResponse
    {
        $state = $this->access->for($request->user());
        abort_if($state === null, 404);

        return ApiResponse::success([
            'usage' => $limits->usage($request->user(), $state),
            'features' => $state->features,
            'status' => $state->status->value,
            'enforced' => $state->enforced,
        ]);
    }

    /** GET /billing/subscription/history — the advocate's own status changes (reason codes, no text). */
    public function history(Request $request): JsonResponse
    {
        $subscription = Subscription::query()->where('user_id', $request->user()->id)->first();
        $events = $subscription === null ? collect() : SubscriptionEvent::query()->with(['planVersion'])
            ->where('subscription_id', $subscription->id)->orderByDesc('id')->limit(100)->get()
            ->each(fn (SubscriptionEvent $e) => $e->setRelation('actor', null));

        return ApiResponse::success([
            'items' => $events->map(fn (SubscriptionEvent $event) => SubscriptionLifecycle::present($event))->values()->all(),
        ]);
    }

    /** POST /billing/plan-change/preview {plan} — what choosing the plan would do now (kind, timing, credit, price). */
    public function preview(Request $request): JsonResponse
    {
        $preview = $this->changes->preview($request->user(), $this->offeredPlan($request));

        return ApiResponse::success($this->previewPayload($preview));
    }

    /** POST /billing/plan-change {plan} — a downgrade / plan change at the period end. */
    public function schedule(Request $request): JsonResponse
    {
        $this->changes->schedule($request->user(), $this->offeredPlan($request));

        return $this->state($request, __('subscriptions_admin.change_scheduled'));
    }

    /** DELETE /billing/plan-change */
    public function cancelScheduled(Request $request): JsonResponse
    {
        $this->changes->cancelScheduled($request->user());

        return $this->state($request, __('subscriptions_admin.change_cancelled'));
    }

    /** POST /billing/cancel — no renewal; access until the period end. */
    public function cancel(Request $request): JsonResponse
    {
        $this->changes->cancel($request->user());

        return $this->state($request, __('subscriptions_admin.cancel_requested'));
    }

    /** DELETE /billing/cancel — undo before the period ends. */
    public function undoCancel(Request $request): JsonResponse
    {
        $this->changes->undoCancel($request->user());

        return $this->state($request, __('subscriptions_admin.cancel_undone'));
    }

    /** POST /billing/trial {plan?} — a plan's free trial (or the platform trial), once per account and phone number. */
    public function trial(Request $request, Trials $trials, Subscriptions $subscriptions, BillingSettings $settings): JsonResponse
    {
        $plan = $request->filled('plan') ? $this->plan($request) : null;
        if ($settings->freeLaunchActive()) {
            ApiAbort::with(__('subscriptions_admin.errors.free_launch_active'), 'free_launch_active', 422);
        }
        if ($plan !== null && ($refusal = $this->catalog->purchaseRefusal($request->user(), $plan, true)) !== null) {
            ApiAbort::with(__('subscriptions_admin.errors.'.$refusal), $refusal, 422);
        }
        $refusal = $trials->refusal($request->user(), $plan);
        if ($refusal !== null) {
            ApiAbort::with(__('subscriptions_admin.errors.'.$refusal), $refusal, 422);
        }
        $started = DB::transaction(fn () => $subscriptions->startTrial($request->user(), $plan, $request->user()));
        if ($started === null || $started->trial_started_at === null) {
            ApiAbort::with(__('subscriptions_admin.errors.trial_used'), Trials::REFUSED_USED, 422);
        }

        return $this->state($request, __('subscriptions_admin.trial_started'), 201);
    }

    /** POST /billing/free-plan {plan} — a price-0 plan, without a payment. */
    public function freePlan(Request $request): JsonResponse
    {
        $this->changes->takeFreePlan($request->user(), $this->plan($request));

        return $this->state($request, __('subscriptions_admin.free_plan_activated'));
    }

    /** GET /billing/plan-invitations — invitation-only plans offered to this advocate (valid invitations). */
    public function invitations(Request $request): JsonResponse
    {
        $items = PlanInvitation::query()->with('plan')->where('user_id', $request->user()->id)->valid()
            ->orderByDesc('id')->get()
            ->filter(fn (PlanInvitation $i) => $i->plan !== null && $i->plan->isAvailableNow())
            ->map(fn (PlanInvitation $i) => [
                'uuid' => $i->uuid,
                'expires_at' => $i->expires_at?->toIso8601String(),
                'plan' => $this->present->plan($i->plan),
            ])->values()->all();

        return ApiResponse::success(['items' => $items]);
    }

    private function plan(Request $request): SubscriptionPlan
    {
        $data = $request->validate(['plan' => ['required', 'uuid']]);

        return SubscriptionPlan::query()->where('uuid', $data['plan'])->firstOrFail();
    }

    /**
     * A plan this advocate may look at: one offered to them now (PlanCatalog::visibleTo: active, in its window, public or
     * validly invited) or the plan they hold. Anything else (hidden, draft, archived, someone else's invitation) is a 404,
     * so a known uuid reveals neither the plan nor its price (KNOWN_ISSUES #185).
     */
    private function offeredPlan(Request $request): SubscriptionPlan
    {
        $plan = $this->plan($request);
        $user = $request->user();
        $holds = Subscription::query()->where('user_id', $user->id)->where('subscription_plan_id', $plan->id)->exists();
        if (! $holds && ! $this->catalog->visibleTo($user)->contains('id', $plan->id)) {
            throw (new ModelNotFoundException)->setModel(SubscriptionPlan::class);
        }

        return $plan;
    }

    /** @param  array<string, mixed>  $preview */
    private function previewPayload(array $preview): array
    {
        return [
            'kind' => $preview['kind'],
            'effective' => $preview['effective'],
            'effective_at' => $preview['effective_at'],
            'is_free' => $preview['is_free'],
            'credit_minor' => $preview['credit_minor'],
            'quote' => $preview['quote'],
            'refusal' => $preview['refusal'],
            'plan' => $this->present->plan($preview['plan']),
            'version' => ['uuid' => $preview['version']->uuid, 'version' => $preview['version']->version],
        ];
    }

    private function state(Request $request, string $message, int $status = 200): JsonResponse
    {
        $state = $this->access->for($request->user(), false);

        return ApiResponse::success([
            'access' => $state?->toArray(),
            'subscription' => $this->present->subscription($state?->subscription),
        ], $message, $status);
    }
}

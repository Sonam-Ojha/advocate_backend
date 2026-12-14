<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\SubscriptionSource;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\SubscriptionEvent;
use App\Services\Admin\AdminAudit;
use App\Services\Admin\SelfBenefit;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\SubscriptionAccess;
use App\Services\Billing\SubscriptionChanges;
use App\Services\Billing\SubscriptionLifecycle;
use App\Services\Billing\Trials;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin subscriptions (Phase 17 D6, D7; docs/SUBSCRIPTION_MANAGEMENT.md): lists (all / trials / expiring), one
 * subscription with its status history, suspend / unsuspend and trial extension. `admin:subscriptions.view|edit`;
 * suspension also `admin.reauth`. Account-level data only (never practice data); changes go through SubscriptionChanges /
 * Trials (lifecycle events, billing audit) and AdminAudit.
 */
class SubscriptionAdminController extends Controller
{
    private const RELATIONS = ['user', 'plan', 'planVersion', 'scheduledVersion.plan'];

    public function __construct(
        private readonly BillingPresenter $present,
        private readonly BillingSettings $settings,
        private readonly SubscriptionAccess $access,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/subscriptions?status=&plan=&source=&search=&expiring_within= */
    public function index(Request $request): JsonResponse
    {
        return $this->list($request, null);
    }

    /** GET /admin/subscriptions/trials — trial rows (running and ended). */
    public function trials(Request $request): JsonResponse
    {
        return $this->list($request, fn (Builder $q) => $q->whereNotNull('trial_started_at')->where('source', SubscriptionSource::Trial->value));
    }

    /** GET /admin/subscriptions/expiring?days=30 — running trials and paid periods that end within the days, soonest first. */
    public function expiring(Request $request): JsonResponse
    {
        $days = max(1, min(365, (int) $request->query('days', '30')));
        $now = CarbonImmutable::now();

        return $this->list($request, fn (Builder $q) => $q
            ->whereIn('status', [SubscriptionStatus::Trial->value, SubscriptionStatus::Active->value])
            ->whereBetween('ends_at', [$now, $now->addDays($days)]), 'ends_at');
    }

    /** GET /admin/subscriptions/{subscription} — account, access, subscription, versions and the status history. */
    public function show(string $subscription): JsonResponse
    {
        return ApiResponse::success($this->detail($this->find($subscription)));
    }

    /** POST /admin/subscriptions/{subscription}/suspend {reason} — read-only until unsuspended. */
    public function suspend(Request $request, string $subscription, SubscriptionChanges $changes): JsonResponse
    {
        $row = $this->find($subscription);
        SelfBenefit::refuse($row->user_id, $request->user());
        $reason = $this->reason($request);
        $before = $row->status->value;
        DB::transaction(fn () => $changes->suspend($row, $request->user(), $reason));
        $this->adminAudit->record('subscription.suspended', 'subscriptions', ['type' => 'user', 'uuid' => $row->user?->uuid],
            ['status' => $before], ['status' => $row->status->value], $reason);

        return ApiResponse::success($this->detail($this->find($subscription)), __('subscriptions_admin.subscription_suspended'));
    }

    /** POST /admin/subscriptions/{subscription}/unsuspend {reason} */
    public function unsuspend(Request $request, string $subscription, SubscriptionChanges $changes): JsonResponse
    {
        $row = $this->find($subscription);
        SelfBenefit::refuse($row->user_id, $request->user());
        $reason = $this->reason($request);
        DB::transaction(fn () => $changes->unsuspend($row, $request->user(), $reason));
        $this->adminAudit->record('subscription.unsuspended', 'subscriptions', ['type' => 'user', 'uuid' => $row->user?->uuid],
            ['status' => SubscriptionStatus::Suspended->value], ['status' => $row->status->value], $reason);

        return ApiResponse::success($this->detail($this->find($subscription)), __('subscriptions_admin.subscription_unsuspended'));
    }

    /** POST /admin/subscriptions/{subscription}/trial/extend {ends_at: Y-m-d, reason} */
    public function extendTrial(Request $request, string $subscription, Trials $trials): JsonResponse
    {
        $row = $this->find($subscription);
        SelfBenefit::refuse($row->user_id, $request->user());
        $data = $request->validate([
            'ends_at' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [], (array) __('subscriptions_admin.attributes'));
        $endsAt = CarbonImmutable::createFromFormat('Y-m-d', $data['ends_at'], $this->settings->timezone())->endOfDay()->utc();
        if ($endsAt->lte(now()) || ($row->ends_at !== null && $endsAt->lte($row->ends_at))) {
            throw ValidationException::withMessages(['ends_at' => [__('subscriptions_admin.errors.date_in_past')]]);
        }
        $before = $row->ends_at?->toIso8601String();
        DB::transaction(fn () => $trials->extend($row, $endsAt, $request->user(), $data['reason']));
        $this->adminAudit->record('subscription.trial_extended', 'subscriptions', ['type' => 'user', 'uuid' => $row->user?->uuid],
            ['ends_at' => $before], ['ends_at' => $row->ends_at->toIso8601String()], $data['reason']);

        return ApiResponse::success($this->detail($this->find($subscription)), __('subscriptions_admin.trial_extended'));
    }

    private function find(string $uuid): Subscription
    {
        return Subscription::query()->with(self::RELATIONS)->where('uuid', $uuid)->firstOrFail();
    }

    private function reason(Request $request): string
    {
        return $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']])['reason'];
    }

    private function list(Request $request, ?callable $scope, string $order = 'id'): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(SubscriptionStatus::class)],
            'source' => ['nullable', Rule::enum(SubscriptionSource::class)],
            'plan' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:100'],
            'expiring_within' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $digits = (string) preg_replace('/\D/', '', $search);
        $now = CarbonImmutable::now();

        $page = Subscription::query()->with(self::RELATIONS)
            ->when($scope, fn (Builder $q) => $scope($q))
            ->when($data['status'] ?? null, fn (Builder $q, $status) => $q->where('status', $status))
            ->when($data['source'] ?? null, fn (Builder $q, $source) => $q->where('source', $source))
            ->when($data['plan'] ?? null, fn (Builder $q, $plan) => $q->whereHas('plan', fn (Builder $p) => $p->where('uuid', $plan)))
            ->when($data['expiring_within'] ?? null, fn (Builder $q, $days) => $q->whereBetween('ends_at', [$now, $now->addDays((int) $days)]))
            ->when($search !== '', fn (Builder $q) => $q->whereHas('user', function (Builder $u) use ($search, $digits) {
                $u->where(function (Builder $w) use ($search, $digits) {
                    Like::any($w, ['users.name', 'users.email'], $search);
                    if (strlen($digits) >= 3) {
                        $w->orWhere('users.phone', 'like', '%'.$digits.'%');
                    }
                });
            }))
            ->orderBy($order === 'ends_at' ? 'ends_at' : 'id', $order === 'ends_at' ? 'asc' : 'desc')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (Subscription $s) => [
            ...$this->present->subscription($s),
            'user' => $this->present->maskedPerson($s->user),
            'days_left' => $s->ends_at !== null && $s->ends_at->isFuture() ? $this->settings->daysUntil($s->ends_at) : null,
        ]));
    }

    /** @return array<string, mixed> */
    private function detail(Subscription $subscription): array
    {
        $events = SubscriptionEvent::query()->with(['actor', 'planVersion'])->where('subscription_id', $subscription->id)
            ->orderByDesc('id')->limit(200)->get();
        $scheduled = $subscription->scheduledVersion;

        return [
            'user' => $this->present->person($subscription->user),
            'access' => $subscription->user === null ? null : $this->access->for($subscription->user, false)?->toArray(),
            'subscription' => $this->present->subscription($subscription),
            'scheduled_change' => $scheduled === null ? null : [
                'plan' => $scheduled->plan === null ? null : ['uuid' => $scheduled->plan->uuid, 'code' => $scheduled->plan->code, 'name' => $scheduled->plan->name],
                'version' => $scheduled->version,
                'at' => $subscription->scheduled_change_at?->toIso8601String(),
            ],
            'events' => $events->map(fn (SubscriptionEvent $event) => SubscriptionLifecycle::present($event))->all(),
        ];
    }
}

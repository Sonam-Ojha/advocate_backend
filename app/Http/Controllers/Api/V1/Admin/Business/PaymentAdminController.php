<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\PaymentStatus;
use App\Enums\ReconciliationStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\SubscriptionPlan;
use App\Services\Admin\AdminAudit;
use App\Services\Analytics\CsvExport;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Services\Billing\PaymentPayloads;
use App\Services\Billing\PaymentReconciliation;
use App\Services\Billing\PaymentRefunds;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin payments (Phase 17 D8, §15; docs/PAYMENT_ARCHITECTURE.md): transactions (filters, masked contacts), failed
 * payments, one payment with its refunds, disputes, coupon, invoice and webhook outcomes, the CSV export, provider status
 * and reconciliation. `admin:payments.view|edit|export`; exports and runs re-authenticate where the routes say so.
 * Account-level data only.
 */
class PaymentAdminController extends Controller
{
    public function __construct(
        private readonly PaymentPayloads $payloads,
        private readonly BillingSettings $settings,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/payments?status=&gateway=&from=&to=&plan=&search=&reconciliation= */
    public function index(Request $request): JsonResponse
    {
        $page = $this->filtered($request)->with(['user', 'invoice'])->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (Payment $p) => $this->payloads->payment($p)),
            'totals' => $this->totals($this->filtered($request)),
        ]);
    }

    /** GET /admin/payments/failed — failed payments to review (same filters). */
    public function failed(Request $request): JsonResponse
    {
        $request->query->set('status', PaymentStatus::Failed->value);

        return $this->index($request);
    }

    /** GET /admin/payments/{payment} */
    public function show(string $payment, PaymentRefunds $refunds): JsonResponse
    {
        $record = Payment::query()->with(['user', 'invoice', 'refunds.requester', 'disputes', 'webhookEvents', 'redemption'])
            ->where('uuid', $payment)->firstOrFail();

        return ApiResponse::success([
            'payment' => $this->payloads->payment($record),
            'refundable_minor' => $refunds->refundable($record),
            'refunds' => $record->refunds->map(fn ($r) => $this->payloads->refund($r, false))->all(),
            'disputes' => $record->disputes->map(fn ($d) => $this->payloads->dispute($d, false))->all(),
            'coupon_redemption' => $record->redemption === null ? null : [
                'status' => $record->redemption->status->value, 'discount_minor' => $record->redemption->discount_minor,
            ],
            'events' => $record->webhookEvents->map(fn ($e) => $this->payloads->webhookEvent($e))->all(),
        ]);
    }

    /** GET /admin/payments/export — CSV (capped, formula guard); `payments.export` + re-authentication. */
    public function export(Request $request): StreamedResponse
    {
        $this->adminAudit->record('payments.exported', 'payments', [], null, ['filters' => $this->filterSummary($request)]);
        $rows = function () use ($request) {
            foreach ($this->filtered($request)->with(['user', 'invoice'])->orderByDesc('id')->lazyById(500) as $p) {
                yield [
                    $p->uuid, $p->created_at?->toIso8601String(), $p->paid_at?->toIso8601String(), $p->status->value, $p->gateway,
                    $p->gateway_payment_id, $p->user?->name, $this->payloads->person($p->user)['email'] ?? null,
                    $p->plan_snapshot['code'] ?? null, $p->base_minor, $p->discount_minor, $p->coupon_code, $p->tax_minor,
                    $p->amount_minor, $p->refunded_minor, $p->currency, $p->refundState(), $p->reconciliation_status?->value,
                    $p->invoice?->number,
                ];
            }
        };

        return CsvExport::download('payments', [
            'payment', 'created_at', 'paid_at', 'status', 'gateway', 'transaction_reference', 'customer', 'email', 'plan',
            'base_minor', 'discount_minor', 'coupon', 'tax_minor', 'amount_minor', 'refunded_minor', 'currency', 'refund_status',
            'reconciliation', 'invoice',
        ], $rows());
    }

    /** GET /admin/payments/providers — configured or not, sandbox, selected; per platform. Never a key. */
    public function providers(PaymentGateways $gateways): JsonResponse
    {
        return ApiResponse::success([
            'providers' => $gateways->providers(),
            'platforms' => $gateways->platformKeys(),
            'store_billing' => ['android' => 'not_integrated', 'ios' => 'not_integrated'],
            'webhook_replay_window_minutes' => intdiv($this->settings->webhookReplayWindowSeconds(), 60),
        ]);
    }

    /** GET /admin/payments/reconciliation — counts by status and the mismatches. */
    public function reconciliation(Request $request): JsonResponse
    {
        $counts = Payment::query()->selectRaw('reconciliation_status, COUNT(*) as total')->groupBy('reconciliation_status')
            ->pluck('total', 'reconciliation_status')->all();
        $page = Payment::query()->with(['user', 'invoice'])->where('reconciliation_status', ReconciliationStatus::Mismatch->value)
            ->orderByDesc('reconciled_at')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            'counts' => array_combine(ReconciliationStatus::values(), array_map(fn ($s) => (int) ($counts[$s] ?? 0), ReconciliationStatus::values())),
            'mismatches' => Paginated::make($page, fn (Payment $p) => $this->payloads->payment($p)),
            'last_checked_at' => Payment::query()->max('reconciled_at'),
        ]);
    }

    /** POST /admin/payments/{payment}/reconcile — asks the gateway now. */
    public function reconcile(Request $request, string $payment, PaymentReconciliation $reconciliation): JsonResponse
    {
        $record = Payment::query()->with(['user', 'invoice'])->where('uuid', $payment)->firstOrFail();
        $before = $record->reconciliation_status?->value;
        $code = $reconciliation->check($record, $request->user());
        $record->refresh()->load(['user', 'invoice']);
        $this->adminAudit->record('payments.reconciled', 'payments', ['type' => 'payment', 'uuid' => $record->uuid],
            ['reconciliation' => $before], ['reconciliation' => $record->reconciliation_status?->value, 'result' => $code]);

        return ApiResponse::success(['code' => $code, 'payment' => $this->payloads->payment($record)]);
    }

    /** POST /admin/payments/reconciliation/run {days?} — recent payments (the daily command does the same). */
    public function runReconciliation(Request $request, PaymentReconciliation $reconciliation): JsonResponse
    {
        $data = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:31']]);
        $days = (int) ($data['days'] ?? config('legalworkspace.subscriptions.reconciliation_days', 3));
        $totals = $reconciliation->run($days, $request->user());
        $this->adminAudit->record('payments.reconciliation_run', 'payments', [], null, ['days' => $days, ...$totals]);

        return ApiResponse::success(['days' => $days, 'totals' => $totals]);
    }

    /** @return Builder<Payment> */
    private function filtered(Request $request): Builder
    {
        $data = validator($request->query(), [
            'status' => ['nullable', Rule::in(PaymentStatus::values())],
            'gateway' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'plan' => ['nullable', 'string', 'max:60'],
            'search' => ['nullable', 'string', 'max:100'],
            'reconciliation' => ['nullable', Rule::in(ReconciliationStatus::values())],
            'refund' => ['nullable', Rule::in(['none', 'partial', 'full'])],
        ])->validate();
        $tz = $this->settings->timezone();

        return Payment::query()
            ->when($data['status'] ?? null, fn (Builder $q, $s) => $q->where('status', $s))
            ->when($data['gateway'] ?? null, fn (Builder $q, $g) => $q->where('gateway', $g))
            ->when($data['reconciliation'] ?? null, fn (Builder $q, $r) => $q->where('reconciliation_status', $r))
            ->when($data['refund'] ?? null, fn (Builder $q, $r) => $q->where('status', match ($r) {
                'full' => PaymentStatus::Refunded->value, 'partial' => PaymentStatus::PartiallyRefunded->value, default => PaymentStatus::Paid->value,
            }))
            ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->where('created_at', '>=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->startOfDay()->utc()))
            ->when($data['to'] ?? null, fn (Builder $q, $d) => $q->where('created_at', '<=', CarbonImmutable::createFromFormat('Y-m-d', $d, $tz)->endOfDay()->utc()))
            ->when($data['plan'] ?? null, function (Builder $q, $plan) {
                $id = SubscriptionPlan::query()->where('uuid', $plan)->orWhere('code', $plan)->value('id');
                $q->where('subscription_plan_id', $id ?? 0);
            })
            ->when(trim((string) ($data['search'] ?? '')) !== '', function (Builder $q) use ($data) {
                $term = trim((string) $data['search']);
                $q->where(function (Builder $w) use ($term) {
                    $w->where('uuid', $term)->orWhere('gateway_payment_id', $term)
                        ->orWhereHas('invoice', fn (Builder $i) => $i->where('number', $term))
                        ->orWhereHas('user', fn (Builder $u) => Like::any($u, ['users.name', 'users.email', 'users.phone'], $term));
                });
            });
    }

    /** @param  Builder<Payment>  $query @return array<string, mixed> */
    private function totals(Builder $query): array
    {
        $row = $query->toBase()->selectRaw('COUNT(*) as n, COALESCE(SUM(CASE WHEN status IN (?, ?, ?) THEN amount_minor ELSE 0 END), 0) as paid, COALESCE(SUM(refunded_minor), 0) as refunded',
            PaymentStatus::paidValues())->first();

        return ['count' => (int) ($row->n ?? 0), 'paid_minor' => (int) ($row->paid ?? 0), 'refunded_minor' => (int) ($row->refunded ?? 0)];
    }

    /** @return array<string, mixed> */
    private function filterSummary(Request $request): array
    {
        return array_filter($request->only(['status', 'gateway', 'from', 'to', 'plan', 'reconciliation', 'refund']), fn ($v) => $v !== null && $v !== '');
    }
}

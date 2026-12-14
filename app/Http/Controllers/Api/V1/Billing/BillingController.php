<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Enums\BillingAuditType;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\SubscriptionPlan;
use App\Services\Analytics\UsageTracking;
use App\Services\Billing\BillingAuditLog;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\Checkout;
use App\Services\Billing\Gateways\MockGateway;
use App\Services\Billing\Gateways\PaymentGateways;
use App\Services\Billing\Invoices;
use App\Services\Billing\PaymentWebhooks;
use App\Services\Billing\PlanCatalog;
use App\Services\Billing\PracticeExport;
use App\Services\Billing\SubscriptionAccess;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * An advocate's own subscription (Phase 11, docs/SUBSCRIPTIONS.md): plans,
 * current status, checkout, payment history, invoices and the data export.
 * These endpoints are outside the subscription check on purpose: a
 * read-only advocate must be able to see the plans, renew and export.
 * Every record is looked up by the signed-in user: another advocate's
 * payment or invoice is a 404.
 */
class BillingController extends Controller
{
    public function __construct(
        private readonly SubscriptionAccess $access,
        private readonly BillingSettings $settings,
        private readonly BillingPresenter $present,
        private readonly PaymentGateways $gateways,
        private readonly Invoices $invoices,
    ) {}

    /**
     * GET /api/v1/billing/plans — plans offered to this advocate, ordered by the Super Admin. Phase 17: active plans
     * inside their promotion window, public or invited (invitation-only); none while plans are hidden (free launch).
     */
    public function plans(Request $request, PlanCatalog $catalog): JsonResponse
    {
        $plans = $catalog->visibleTo($request->user());

        return ApiResponse::success([
            'plans' => $plans->map(fn (SubscriptionPlan $plan) => $this->present->plan($plan))->all(),
            'payments' => $this->gateways->payload(),
            'trial_days' => $this->settings->trialEnabled() ? $this->settings->trialDays() : 0,
            'grace_days' => $this->settings->graceDays(),
            'plans_visible' => $this->settings->plansVisible(),
            'purchases_enabled' => $this->settings->purchasesEnabled(),
            'free_launch' => $this->settings->freeLaunchActive(),
        ]);
    }

    /** GET /api/v1/billing/subscription — where the advocate stands now. */
    public function subscription(Request $request): JsonResponse
    {
        $state = $this->access->for($request->user());

        return ApiResponse::success([
            'access' => $state?->toArray(),
            'subscription' => $this->present->subscription($state?->subscription),
            'payments' => $this->gateways->payload(),
            'grace_days' => $this->settings->graceDays(),
            'reminder_days' => $this->settings->reminderDays(),
        ]);
    }

    /** POST /api/v1/billing/checkout {plan} — starts a payment (first purchase or renewal). */
    public function checkout(Request $request, Checkout $checkout): JsonResponse
    {
        // Phase 17 group B (docs/PAYMENT_ARCHITECTURE.md): `request_id` = idempotency key (one per attempt; a retry after
        // a failure or cancellation sends a new one), `coupon` = one code. The amount is always fixed by the server.
        $data = $request->validate([
            'plan' => ['required', 'uuid'],
            'request_id' => ['nullable', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'coupon' => ['nullable', 'string', 'max:40'],
        ]);
        $plan = SubscriptionPlan::query()->where('uuid', $data['plan'])->firstOrFail();

        $started = $checkout->start($request->user(), $plan, [
            'request_id' => $data['request_id'] ?? null,
            'coupon' => $data['coupon'] ?? null,
            'platform' => UsageTracking::platform($request, $request->user()),
        ]);

        return ApiResponse::success([
            'payment' => $this->present->payment($started['payment']->loadMissing('invoice')),
            'checkout' => $started['checkout'],
            'reused' => $started['reused'],
        ], __('billing.checkout_started'), $started['reused'] ? 200 : 201);
    }

    /** GET /api/v1/billing/payments */
    public function payments(Request $request): JsonResponse
    {
        $page = Payment::query()->with('invoice')->where('user_id', $request->user()->id)
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (Payment $payment) => $this->present->payment($payment)));
    }

    /** GET /api/v1/billing/payments/{payment} — the client polls this after the gateway checkout. */
    public function payment(Request $request, string $payment): JsonResponse
    {
        return ApiResponse::success([
            'payment' => $this->present->payment($this->findPayment($request, $payment)),
            'access' => $this->access->for($request->user())?->toArray(),
        ]);
    }

    /**
     * POST /api/v1/billing/payments/{payment}/simulate {outcome: success|failure}
     *
     * Development sandbox only (BILLING_GATEWAY=mock, never in production;
     * 404 otherwise). It builds a signed sandbox event and runs it through
     * the same verification and processing as a real webhook.
     */
    public function simulate(Request $request, string $payment, PaymentWebhooks $webhooks): JsonResponse
    {
        $gateway = $this->gateways->active();
        abort_unless($gateway instanceof MockGateway, 404);

        $data = $request->validate(['outcome' => ['required', Rule::in(['success', 'failure'])]]);
        $record = $this->findPayment($request, $payment);
        abort_unless($record->gateway === $gateway->key(), 404);

        $body = $gateway->eventBody($record, $data['outcome'] === 'success');
        $signed = Request::create('/', 'POST', [], [], [], [], $body);
        $signed->headers->set(MockGateway::SIGNATURE_HEADER, $gateway->sign($body));
        $event = $gateway->parseWebhook($signed);
        abort_if($event === null, 422);

        $outcome = $webhooks->process($gateway->key(), $event, $body);

        return ApiResponse::success([
            'outcome' => $outcome,
            'payment' => $this->present->payment($this->findPayment($request, $payment)),
            'access' => $this->access->for($request->user())?->toArray(),
        ]);
    }

    /** GET /api/v1/billing/invoices */
    public function invoices(Request $request): JsonResponse
    {
        $page = Invoice::query()->with('payment')->where('user_id', $request->user()->id)
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (Invoice $invoice) => $this->invoices->present($invoice)));
    }

    /** GET /api/v1/billing/invoices/{invoice} */
    public function invoice(Request $request, string $invoice): JsonResponse
    {
        return ApiResponse::success($this->invoices->present($this->findInvoice($request, $invoice)));
    }

    /** GET /api/v1/billing/invoices/{invoice}/download — the invoice as a PDF. */
    public function downloadInvoice(Request $request, string $invoice): Response
    {
        $record = $this->findInvoice($request, $invoice);

        return response($this->invoices->pdf($record), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$record->number.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * GET /api/v1/billing/export — the advocate's own clients, cases, notes,
     * hearings, tasks and document list as a JSON file. Available in every
     * access state, including read-only mode.
     */
    public function export(Request $request, PracticeExport $export, BillingAuditLog $audit): Response
    {
        $data = $export->build($request);
        $audit->record(BillingAuditType::DataExported, $request->user(), $request->user(), ['counts' => $data['counts']]);

        return response((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="practice-export-'.now()->format('Ymd-His').'.json"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findPayment(Request $request, string $uuid): Payment
    {
        return Payment::query()->with(['invoice', 'plan'])->where('user_id', $request->user()->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function findInvoice(Request $request, string $uuid): Invoice
    {
        return Invoice::query()->with('payment.refunds')->where('user_id', $request->user()->id)->where('uuid', $uuid)->firstOrFail();
    }
}

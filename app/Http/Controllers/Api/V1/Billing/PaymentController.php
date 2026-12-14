<?php

namespace App\Http\Controllers\Api\V1\Billing;

use App\Enums\ComplimentaryType;
use App\Enums\RefundStatus;
use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\Payment;
use App\Models\PaymentRefund;
use App\Models\SubscriptionPlan;
use App\Services\Billing\BillingPresenter;
use App\Services\Billing\ComplimentaryAccessManager;
use App\Services\Billing\CouponEngine;
use App\Services\Billing\Invoices;
use App\Services\Billing\PaymentAttempts;
use App\Services\Billing\PaymentPricing;
use App\Services\Billing\PaymentReconciliation;
use App\Services\Billing\SubscriptionAccess;
use App\Support\Api\ApiAbort;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An advocate's own payments (Phase 17 group B, docs/PAYMENT_ARCHITECTURE.md): coupon / price quote, cancelling an
 * unpaid payment, a server-side status check, and refunds (credit notes) of their own payments. Inside the advocate
 * billing group (outside the subscription check). Every record is looked up by the signed-in user: another advocate's
 * payment or refund is a 404. Nothing here can mark a payment paid except the server's own gateway status check.
 */
class PaymentController extends Controller
{
    public function __construct(
        private readonly BillingPresenter $present,
        private readonly Invoices $invoices,
    ) {}

    /**
     * POST /api/v1/billing/quote {plan, coupon?} — what the advocate would pay now (plan discounts, upgrade credit,
     * coupon, tax). The same calculation the checkout makes; nothing is reserved.
     */
    public function quote(Request $request, PaymentPricing $pricing, CouponEngine $coupons, ComplimentaryAccessManager $complimentary): JsonResponse
    {
        $data = $request->validate(['plan' => ['required', 'uuid'], 'coupon' => ['nullable', 'string', 'max:40']]);
        $user = $request->user();
        $plan = SubscriptionPlan::query()->where('uuid', $data['plan'])->firstOrFail();
        if ($complimentary->current($user)?->type === ComplimentaryType::Lifetime) {
            ApiAbort::with(__('billing.errors.complimentary_lifetime'), 'complimentary_lifetime', 422);
        }
        $preview = $pricing->preview($user, $plan);
        if ($preview['refusal'] !== null) {
            $this->refuse($preview['refusal']);
        }

        $discount = 0;
        $couponPayload = null;
        $code = trim((string) ($data['coupon'] ?? ''));
        if ($code !== '') {
            $coupon = $coupons->find($code);
            if ($coupon === null) {
                $this->refuse('coupon_invalid');
            }
            $result = $coupons->evaluate($coupon, $user, $plan, $pricing->couponBase($preview['version']), $preview['version']->currency);
            if ($result['refusal'] !== null) {
                $this->refuse($result['refusal']);
            }
            $discount = $result['discount_minor'];
            $couponPayload = ['code' => Coupon::normalize($code), 'type' => $coupon->type->value, 'value' => $coupon->value];
        }
        $quote = $pricing->quote($preview['version'], $preview['credit_minor'], $discount);

        return ApiResponse::success([
            'plan' => ['uuid' => $plan->uuid, 'code' => $plan->code, 'name' => $plan->localizedName()],
            'kind' => $preview['kind'],
            'is_free' => $preview['is_free'],
            'coupon' => $couponPayload === null ? null : [...$couponPayload, 'discount_minor' => $quote['extra_discount_minor']],
            'quote' => $quote,
        ]);
    }

    /** POST /api/v1/billing/payments/{payment}/cancel — an unpaid payment; retry = a new checkout with a new request_id. */
    public function cancel(Request $request, string $payment, PaymentAttempts $attempts): JsonResponse
    {
        $record = $attempts->cancel($this->findPayment($request, $payment), $request->user());

        return ApiResponse::success(['payment' => $this->present->payment($record->load('invoice'))], __('payments_admin.payment_cancelled'));
    }

    /**
     * POST /api/v1/billing/payments/{payment}/verify — asks the gateway (server side) where the payment stands; a
     * payment the gateway reports paid is applied through the webhook path. The client's word is never trusted.
     */
    public function verify(Request $request, string $payment, PaymentReconciliation $reconciliation, SubscriptionAccess $access): JsonResponse
    {
        $record = $this->findPayment($request, $payment);
        if ($record->status->isOpen() || $record->status->value === 'failed') {
            $reconciliation->check($record);
        }

        return ApiResponse::success([
            'payment' => $this->present->payment($record->refresh()->load('invoice')),
            'access' => $access->for($request->user())?->toArray(),
        ]);
    }

    /** GET /api/v1/billing/refunds — refunds of the advocate's own payments (credit notes once succeeded). */
    public function refunds(Request $request): JsonResponse
    {
        $page = PaymentRefund::query()->with('payment.invoice')->where('user_id', $request->user()->id)
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (PaymentRefund $refund) => [
            'uuid' => $refund->uuid,
            'type' => $refund->type,
            'status' => $refund->status->value,
            'amount_minor' => $refund->amount_minor,
            'currency' => $refund->currency,
            'credit_note_number' => $refund->credit_note_number,
            'requested_at' => $refund->requested_at?->toIso8601String(),
            'succeeded_at' => $refund->succeeded_at?->toIso8601String(),
            'payment' => ['uuid' => $refund->payment->uuid, 'invoice' => $refund->payment->invoice?->number],
        ]));
    }

    /** GET /api/v1/billing/refunds/{refund}/credit-note — the credit note PDF of a succeeded refund. */
    public function creditNote(Request $request, string $refund): Response
    {
        $record = PaymentRefund::query()->with('payment.invoice')->where('user_id', $request->user()->id)
            ->where('uuid', $refund)->where('status', RefundStatus::Succeeded->value)->firstOrFail();

        return response($this->invoices->creditNotePdf($record), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$record->credit_note_number.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findPayment(Request $request, string $uuid): Payment
    {
        return Payment::query()->with(['plan', 'user'])->where('user_id', $request->user()->id)->where('uuid', $uuid)->firstOrFail();
    }

    private function refuse(string $code): never
    {
        ApiAbort::with(__('payments_admin.errors.'.$code), $code, 422);
    }
}

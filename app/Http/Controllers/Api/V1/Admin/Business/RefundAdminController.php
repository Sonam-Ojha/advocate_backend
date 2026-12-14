<?php

namespace App\Http\Controllers\Api\V1\Admin\Business;

use App\Enums\DisputeStatus;
use App\Enums\RefundStatus;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentDispute;
use App\Models\PaymentRefund;
use App\Services\Admin\AdminAudit;
use App\Services\Billing\Invoices;
use App\Services\Billing\PaymentDisputes;
use App\Services\Billing\PaymentPayloads;
use App\Services\Billing\PaymentRefunds;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Super Admin refunds and disputes (Phase 17 §15). A refund needs `admin:payments.refund`, a fresh re-authentication
 * (`admin.reauth`), a reason and `confirm: true`; it is successful only when the provider confirms it (status check or
 * webhook; the mock gateway simulates the provider in development). Disputes come from webhooks or are recorded by an
 * admin (`payments.edit`, reason required). Every change goes to the admin and billing audit logs.
 */
class RefundAdminController extends Controller
{
    public function __construct(
        private readonly PaymentPayloads $payloads,
        private readonly AdminAudit $adminAudit,
    ) {}

    /** GET /admin/payments/refunds?status= */
    public function index(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', Rule::in(RefundStatus::values())]])['status'] ?? null;
        $page = PaymentRefund::query()->with(['payment.user', 'requester'])
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (PaymentRefund $r) => $this->payloads->refund($r)));
    }

    /** POST /admin/payments/{payment}/refunds {amount_minor?, reason, confirm: true} — null amount = everything still refundable. */
    public function store(Request $request, string $payment, PaymentRefunds $refunds): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'confirm' => ['required', 'boolean', 'accepted'],
        ], [], (array) __('payments_admin.attributes'));
        $record = Payment::query()->with(['user', 'invoice'])->where('uuid', $payment)->firstOrFail();
        $before = ['status' => $record->status->value, 'refunded_minor' => (int) $record->refunded_minor];

        $refund = $refunds->request($record, isset($data['amount_minor']) ? (int) $data['amount_minor'] : null, $data['reason'], $request->user());
        $record->refresh();
        $this->adminAudit->record('payments.refund_requested', 'payments', ['type' => 'payment', 'uuid' => $record->uuid], $before, [
            'status' => $record->status->value, 'refunded_minor' => (int) $record->refunded_minor,
            'refund' => $refund->uuid, 'refund_status' => $refund->status->value, 'amount_minor' => $refund->amount_minor,
        ], $data['reason']);

        return ApiResponse::success(['refund' => $this->payloads->refund($refund->load(['payment.user', 'requester']))], __('payments_admin.refund_requested'), 201);
    }

    /** POST /admin/payments/refunds/{refund}/sync — asks the provider for the refund's status (or resends an unsent one). */
    public function sync(Request $request, string $refund, PaymentRefunds $refunds): JsonResponse
    {
        $record = PaymentRefund::query()->with(['payment.user', 'requester'])->where('uuid', $refund)->firstOrFail();
        $before = $record->status->value;
        $record = $refunds->sync($record, $request->user());
        $this->adminAudit->record('payments.refund_checked', 'payments', ['type' => 'refund', 'uuid' => $record->uuid],
            ['status' => $before], ['status' => $record->status->value]);

        return ApiResponse::success(['refund' => $this->payloads->refund($record->load(['payment.user', 'requester']))]);
    }

    /** GET /admin/payments/refunds/{refund}/credit-note — PDF of a succeeded refund. */
    public function creditNote(string $refund, Invoices $invoices): Response
    {
        $record = PaymentRefund::query()->with('payment.invoice')->where('uuid', $refund)->where('status', RefundStatus::Succeeded->value)->firstOrFail();

        return response($invoices->creditNotePdf($record), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$record->credit_note_number.'.pdf"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** GET /admin/payments/disputes?status= */
    public function disputes(Request $request): JsonResponse
    {
        $status = $request->validate(['status' => ['nullable', Rule::in(DisputeStatus::values())]])['status'] ?? null;
        $page = PaymentDispute::query()->with('payment.user')
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (PaymentDispute $d) => $this->payloads->dispute($d)));
    }

    /** POST /admin/payments/{payment}/disputes {amount_minor?, reason_code?, reason} */
    public function storeDispute(Request $request, string $payment, PaymentDisputes $disputes): JsonResponse
    {
        $data = $request->validate([
            'amount_minor' => ['nullable', 'integer', 'min:1'],
            'reason_code' => ['nullable', 'string', 'max:80'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ], [], (array) __('payments_admin.attributes'));
        $record = Payment::query()->with('user')->where('uuid', $payment)->firstOrFail();
        $dispute = $disputes->record($record, isset($data['amount_minor']) ? (int) $data['amount_minor'] : null, $data['reason_code'] ?? null, $data['reason'], $request->user());
        $this->adminAudit->record('payments.dispute_recorded', 'payments', ['type' => 'payment', 'uuid' => $record->uuid], null,
            ['dispute' => $dispute->uuid, 'status' => $dispute->status->value, 'amount_minor' => $dispute->amount_minor], $data['reason']);

        return ApiResponse::success(['dispute' => $this->payloads->dispute($dispute->load('payment.user'))], __('payments_admin.dispute_recorded'), 201);
    }

    /** PATCH /admin/payments/disputes/{dispute} {status, reason} */
    public function updateDispute(Request $request, string $dispute, PaymentDisputes $disputes): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(DisputeStatus::values())],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [], (array) __('payments_admin.attributes'));
        $record = PaymentDispute::query()->with('payment.user')->where('uuid', $dispute)->firstOrFail();
        $before = $record->status->value;
        $disputes->update($record, DisputeStatus::from($data['status']), $data['reason'], $request->user());
        $this->adminAudit->record('payments.dispute_updated', 'payments', ['type' => 'dispute', 'uuid' => $record->uuid],
            ['status' => $before], ['status' => $record->status->value], $data['reason']);

        return ApiResponse::success(['dispute' => $this->payloads->dispute($record)], __('payments_admin.dispute_updated'));
    }
}

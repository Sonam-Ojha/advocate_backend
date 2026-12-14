<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Enums\ChamberPermission;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\ClientPayment;
use App\Services\Finance\ClientPayments;
use App\Services\Finance\FinanceAccess;
use App\Services\Finance\FinanceDocuments;
use App\Services\Finance\FinanceExports;
use App\Services\Finance\FinancePayloads;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Payments received from clients and their receipts (Phase 13). Rules live in ClientPayments. */
class PaymentController extends Controller
{
    private const WITH = ['client', 'legalCase', 'allocations.fee', 'recorder'];

    public function __construct(
        private readonly FinanceAccess $access,
        private readonly ClientPayments $payments,
        private readonly FinanceDocuments $documents,
        private readonly FinancePayloads $payloads,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());
        $filters = $request->validate([
            'client' => ['nullable', 'uuid'],
            'case' => ['nullable', 'uuid'],
            'method' => ['nullable', Rule::in(PaymentMethod::values())],
            'kind' => ['nullable', Rule::in(['advance', 'voided'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $page = $this->access->payments($context)->with(self::WITH)
            ->when($filters['client'] ?? null, fn (Builder $q, $uuid) => $q->whereHas('client', fn (Builder $c) => $c->where('uuid', $uuid)))
            ->when($filters['case'] ?? null, fn (Builder $q, $uuid) => $q->whereHas('legalCase', fn (Builder $c) => $c->where('uuid', $uuid)))
            ->when($filters['method'] ?? null, fn (Builder $q, $method) => $q->where('method', $method))
            ->when(($filters['kind'] ?? null) === 'advance', fn (Builder $q) => $q->whereNull('voided_at')->whereColumn('allocated_minor', '<', 'amount_minor'))
            ->when(($filters['kind'] ?? null) === 'voided', fn (Builder $q) => $q->whereNotNull('voided_at'))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('paid_on', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('paid_on', '<=', $to))
            ->orderByDesc('paid_on')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (ClientPayment $payment) => $this->payloads->payment($payment)),
            'can_manage' => $context->can(ChamberPermission::ManageFinances),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'fee' => ['nullable', 'uuid'],
            'client' => ['required_without:fee', 'nullable', 'uuid'],
            'case' => ['nullable', 'uuid'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:'.(int) config('legalworkspace.finance.max_amount_minor')],
            'method' => ['required', Rule::in(PaymentMethod::values())],
            'reference' => ['nullable', 'string', 'max:120'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$this->access->today($context)],
            'notes' => ['nullable', 'string', 'max:500'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
        ]);
        [$payment, $created] = $this->payments->record($context, $data);

        return ApiResponse::success(
            $this->payloads->payment($payment->load(self::WITH)),
            $created ? __('finance.payment_recorded') : __('finance.payment_already_recorded'),
            $created ? 201 : 200,
        );
    }

    public function show(Request $request, string $payment): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success($this->payloads->payment($this->access->findPayment($context, $payment)->load(self::WITH)));
    }

    public function void(Request $request, string $payment): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $record = $this->payments->void($context, $this->access->findPayment($context, $payment), $data['reason']);

        return ApiResponse::success($this->payloads->payment($record->load(self::WITH)), __('finance.payment_voided'));
    }

    public function receipt(Request $request, string $payment): Response
    {
        $context = $this->access->viewer($request->user());
        $record = $this->access->findPayment($context, $payment);

        return FinanceExports::file($this->documents->receiptPdf($record), 'application/pdf', 'receipt-'.$record->receipt_number.'.pdf', $request->boolean('inline'));
    }
}

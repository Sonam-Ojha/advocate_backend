<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Enums\ChamberPermission;
use App\Enums\FeePaymentStatus;
use App\Enums\FeeStatus;
use App\Enums\FeeType;
use App\Http\Controllers\Controller;
use App\Models\ClientFee;
use App\Services\Finance\ClientFees;
use App\Services\Finance\ClientPayments;
use App\Services\Finance\FeeNotices;
use App\Services\Finance\FinanceAccess;
use App\Services\Finance\FinanceDocuments;
use App\Services\Finance\FinanceExports;
use App\Services\Finance\FinancePayloads;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Client fee records / invoices (Phase 13). Rules live in App\Services\Finance\ClientFees. */
class FeeController extends Controller
{
    private const NUMBER = ['nullable', 'string', 'max:60', 'regex:/^[\p{L}\p{N}][\p{L}\p{N} .\/_-]*$/u'];

    public function __construct(
        private readonly FinanceAccess $access,
        private readonly ClientFees $fees,
        private readonly ClientPayments $payments,
        private readonly FeeNotices $notices,
        private readonly FinanceDocuments $documents,
        private readonly FinancePayloads $payloads,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());
        $today = $this->access->today($context);
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'client' => ['nullable', 'uuid'],
            'case' => ['nullable', 'uuid'],
            'status' => ['nullable', Rule::in([...FeeStatus::values(), ...FeePaymentStatus::values(), 'owing'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $query = $this->access->fees($context)->with(['client', 'legalCase'])
            ->when($filters['client'] ?? null, fn (Builder $q, $uuid) => $q->whereHas('client', fn (Builder $c) => $c->where('uuid', $uuid)))
            ->when($filters['case'] ?? null, fn (Builder $q, $uuid) => $q->whereHas('legalCase', fn (Builder $c) => $c->where('uuid', $uuid)))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('issue_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('issue_date', '<=', $to));
        if (($term = trim((string) ($filters['q'] ?? ''))) !== '') {
            $query->where(fn (Builder $w) => $w->where(fn (Builder $x) => Like::any($x, ['client_fees.title', 'client_fees.number'], $term))
                ->orWhereHas('client', fn (Builder $c) => Like::any($c, ['clients.name'], $term)));
        }
        $this->filterStatus($query, $filters['status'] ?? null, $today);

        $page = $query->orderByRaw('CASE WHEN client_fees.issue_date IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('client_fees.issue_date')->orderByDesc('client_fees.id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (ClientFee $fee) => $this->payloads->fee($fee, $today)),
            'can_manage' => $context->can(ChamberPermission::ManageFinances),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate([
            'client' => ['required', 'uuid'],
            'issue' => ['sometimes', 'boolean'],
            'number' => self::NUMBER,
            ...$this->rules(true),
        ]);
        $fee = $this->fees->create($context, $data);

        return ApiResponse::success($this->detail($context, $fee), __('finance.fee_saved'), 201);
    }

    public function show(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success($this->detail($context, $this->access->findFee($context, $fee)));
    }

    public function update(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $record = $this->fees->update($context, $this->access->findFee($context, $fee), $request->validate($this->rules(false)));

        return ApiResponse::success($this->detail($context, $record), __('finance.fee_saved'));
    }

    public function issue(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate(['number' => self::NUMBER]);
        $record = $this->fees->issue($context, $this->access->findFee($context, $fee), $data['number'] ?? null);

        return ApiResponse::success($this->detail($context, $record), __('finance.fee_issued'));
    }

    public function cancel(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $record = $this->fees->cancel($context, $this->access->findFee($context, $fee), $data['reason']);

        return ApiResponse::success($this->detail($context, $record), __('finance.fee_cancelled'));
    }

    public function destroy(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $this->fees->delete($context, $this->access->findFee($context, $fee));

        return ApiResponse::success(null, __('finance.fee_deleted'));
    }

    public function applyAdvance(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate(['amount_minor' => ['nullable', 'integer', 'min:1']]);
        $record = $this->access->findFee($context, $fee);
        $this->payments->applyAdvance($context, $record, isset($data['amount_minor']) ? (int) $data['amount_minor'] : null);

        return ApiResponse::success($this->detail($context, $record->refresh()), __('finance.advance_applied'));
    }

    public function remind(Request $request, string $fee): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $record = $this->access->findFee($context, $fee);
        $this->notices->remindNow($context, $record, $this->access->today($context));

        return ApiResponse::success($this->detail($context, $record->refresh()), __('finance.reminder_sent'));
    }

    public function pdf(Request $request, string $fee): Response
    {
        $context = $this->access->viewer($request->user());
        $record = $this->access->findFee($context, $fee);

        return FinanceExports::file($this->documents->invoicePdf($record), 'application/pdf', 'invoice-'.($record->number ?? 'draft').'.pdf', $request->boolean('inline'));
    }

    /** @return array<string, mixed> */
    private function detail(PracticeContext $context, ClientFee $fee): array
    {
        $fee->load(['client.user', 'legalCase', 'items']);

        return $this->payloads->fee(
            $fee, $this->access->today($context), true, $context->can(ChamberPermission::ManageFinances),
            $fee->client ? $this->payments->advanceBalance($context, $fee->client) : 0,
        );
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';
        $max = (int) config('legalworkspace.finance.max_amount_minor');
        $date = ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];

        return [
            'case' => ['sometimes', 'nullable', 'uuid'],
            'title' => [$need, 'string', 'min:2', 'max:200'],
            'fee_type' => [$need, Rule::in(FeeType::values())],
            'items' => [$need, 'array', 'min:1', 'max:50'],
            'items.*.description' => ['required', 'string', 'max:300'],
            'items.*.quantity' => ['sometimes', 'numeric', 'gt:0', 'max:99999'],
            'items.*.rate_minor' => ['required', 'integer', 'min:0', 'max:'.$max],
            'discount_minor' => ['sometimes', 'integer', 'min:0', 'max:'.$max],
            'tax_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'issue_date' => $date,
            'due_date' => $date,
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'private_notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @param  Builder<ClientFee>  $query */
    private function filterStatus(Builder $query, ?string $status, string $today): void
    {
        if ($status === null) {
            return;
        }
        if (in_array($status, FeeStatus::values(), true)) {
            $query->where('client_fees.status', $status);

            return;
        }
        $query->where('client_fees.status', FeeStatus::Issued->value);
        $notOverdue = fn (Builder $w) => $w->whereNull('due_date')->orWhereDate('due_date', '>=', $today);
        match ($status) {
            'paid' => $query->whereColumn('paid_minor', '>=', 'total_minor'),
            'owing' => $query->whereColumn('paid_minor', '<', 'total_minor'),
            'overdue' => $query->whereColumn('paid_minor', '<', 'total_minor')->whereDate('due_date', '<', $today),
            'unpaid' => $query->where('paid_minor', 0)->where('total_minor', '>', 0)->where($notOverdue),
            'partially_paid' => $query->where('paid_minor', '>', 0)->whereColumn('paid_minor', '<', 'total_minor')->where($notOverdue),
            default => null,
        };
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Enums\ChamberPermission;
use App\Enums\FinanceAuditType;
use App\Http\Controllers\Controller;
use App\Models\FinanceAudit;
use App\Services\Finance\FinanceAccess;
use App\Services\Finance\FinanceAuditLog;
use App\Services\Finance\FinanceExports;
use App\Services\Finance\FinanceReports;
use App\Services\Finance\FinanceSettings;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/** Financial dashboard, reports, exports, audit and the practice's finance settings (Phase 13). */
class ReportController extends Controller
{
    public function __construct(
        private readonly FinanceAccess $access,
        private readonly FinanceReports $reports,
        private readonly FinanceExports $exports,
        private readonly FinanceSettings $settings,
        private readonly FinanceAuditLog $audit,
    ) {}

    public function dashboard(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success([
            ...$this->reports->dashboard($context, $this->reports->period($context, $this->range($request))),
            'can_manage' => $context->can(ChamberPermission::ManageFinances),
        ]);
    }

    /** Income and expenses of a period: totals, months, categories, cases. */
    public function report(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());
        $period = $this->reports->period($context, $this->range($request));

        return ApiResponse::success([
            'period' => $period,
            'summary' => $this->reports->summary($context, $period['from'], $period['to']),
            'outstanding' => $this->reports->outstanding($context),
            'monthly' => $this->reports->monthly($context, $period['from'], $period['to']),
            'cases' => $this->reports->cases($context, $period['from'], $period['to']),
        ]);
    }

    /** Client-wise outstanding today. */
    public function outstanding(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success([
            'totals' => $this->reports->outstanding($context),
            'clients' => $this->reports->clients($context, $request->boolean('owing')),
            'today' => $this->access->today($context),
        ]);
    }

    public function export(Request $request): Response
    {
        $context = $this->access->viewer($request->user());
        $data = $request->validate(['format' => ['required', Rule::in(['pdf', 'xlsx'])]]);
        $period = $this->reports->period($context, $this->range($request));

        return $this->exports->response($context, $period['from'], $period['to'], $data['format']);
    }

    public function audit(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());
        $data = $request->validate(['type' => ['nullable', Rule::in(FinanceAuditType::values())]]);
        $page = FinanceAudit::query()->where('organization_id', $context->organization->id)->with('actor')
            ->when($data['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success(Paginated::make($page, fn (FinanceAudit $audit) => $this->audit->present($audit)));
    }

    public function settings(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success([
            ...$this->settings->present($this->settings->for($context->organization), $context->organization),
            'can_manage' => $context->can(ChamberPermission::ManageFinances),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $prefix = ['sometimes', 'string', 'max:20', 'regex:/^[\p{L}\p{N}][\p{L}\p{N}\/_-]*$/u'];
        $data = $request->validate([
            'invoice_prefix' => $prefix,
            'receipt_prefix' => $prefix,
            'invoice_next_number' => ['sometimes', 'integer', 'min:1', 'max:999999999'],
            'receipt_next_number' => ['sometimes', 'integer', 'min:1', 'max:999999999'],
            'number_padding' => ['sometimes', 'integer', 'min:1', 'max:8'],
            'number_with_year' => ['sometimes', 'boolean'],
            'default_due_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'reminders_enabled' => ['sometimes', 'boolean'],
            'reminder_days' => ['sometimes', 'array', 'max:5'],
            'reminder_days.*' => ['integer', 'min:0', 'max:60', 'distinct'],
            'overdue_reminder_every' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'business_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'business_address' => ['sometimes', 'nullable', 'string', 'max:400'],
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:40'],
            'tax_label' => ['sometimes', 'nullable', 'string', 'max:30'],
            'invoice_terms' => ['sometimes', 'nullable', 'string', 'max:600'],
        ]);
        $settings = $this->settings->for($context->organization);
        // Every key was validated above; forceFill also moves the two counters, which are not mass-assignable.
        $settings->forceFill([...$data, 'updated_by' => $context->user->id])->save();
        $this->audit->record($context->organization, $context->user, FinanceAuditType::SettingsUpdated, 'settings', null, ['fields' => array_keys($data)]);

        return ApiResponse::success([
            ...$this->settings->present($settings, $context->organization), 'can_manage' => true,
        ], __('finance.settings_saved'));
    }

    /** @return array<string, mixed> */
    private function range(Request $request): array
    {
        return $request->validate([
            'period' => ['nullable', Rule::in(['month', 'quarter', 'year', 'last_12_months', 'custom'])],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d', 'before_or_equal:2100-12-31'],
        ]);
    }
}

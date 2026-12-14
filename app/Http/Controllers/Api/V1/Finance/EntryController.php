<?php

namespace App\Http\Controllers\Api\V1\Finance;

use App\Enums\ChamberPermission;
use App\Enums\FinanceCategory;
use App\Enums\FinanceDirection;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\FinanceEntry;
use App\Rules\DocumentFile;
use App\Services\Finance\FinanceAccess;
use App\Services\Finance\FinanceEntries;
use App\Services\Finance\FinancePayloads;
use App\Services\Practice\PracticeContext;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Expenses and other income, their categories and attached bills (Phase 13). */
class EntryController extends Controller
{
    private const WITH = ['customCategory', 'legalCase', 'client', 'files', 'author'];

    public function __construct(
        private readonly FinanceAccess $access,
        private readonly FinanceEntries $entries,
        private readonly FinancePayloads $payloads,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());
        $filters = $request->validate([
            'direction' => ['nullable', Rule::in(FinanceDirection::values())],
            'category' => ['nullable', Rule::in(FinanceCategory::values())],
            'custom_category' => ['nullable', 'uuid'],
            'case' => ['nullable', 'uuid'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $query = $this->access->entries($context)->with(self::WITH)
            ->when($filters['direction'] ?? null, fn (Builder $q, $direction) => $q->where('direction', $direction))
            ->when($filters['category'] ?? null, fn (Builder $q, $category) => $q->where('category', $category))
            ->when($filters['custom_category'] ?? null, fn (Builder $q, $uuid) => $q->whereHas('customCategory', fn (Builder $c) => $c->where('uuid', $uuid)))
            ->when($filters['case'] ?? null, fn (Builder $q, $uuid) => $q->whereHas('legalCase', fn (Builder $c) => $c->where('uuid', $uuid)))
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('entry_date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('entry_date', '<=', $to));
        if (($term = trim((string) ($filters['q'] ?? ''))) !== '') {
            $query->where(fn (Builder $w) => Like::any($w, ['finance_entries.description', 'finance_entries.party', 'finance_entries.reference'], $term));
        }
        $total = (int) (clone $query)->sum('amount_minor');
        $page = $query->orderByDesc('entry_date')->orderByDesc('id')->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (FinanceEntry $entry) => $this->payloads->entry($entry)),
            'total_minor' => $total,
            'can_manage' => $context->can(ChamberPermission::ManageFinances),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate(['direction' => ['required', Rule::in(FinanceDirection::values())], ...$this->rules($context, true)]);
        $entry = $this->entries->create($context, $data);
        foreach ((array) $request->file('files', []) as $file) {
            $this->entries->addFile($context, $entry, $file);
        }

        return ApiResponse::success($this->payloads->entry($entry->load(self::WITH)), __('finance.entry_saved'), 201);
    }

    public function show(Request $request, string $entry): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success($this->payloads->entry($this->access->findEntry($context, $entry)->load(self::WITH)));
    }

    public function update(Request $request, string $entry): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $record = $this->entries->update($context, $this->access->findEntry($context, $entry), $request->validate($this->rules($context, false)));

        return ApiResponse::success($this->payloads->entry($record->load(self::WITH)), __('finance.entry_saved'));
    }

    public function destroy(Request $request, string $entry): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $this->entries->delete($context, $this->access->findEntry($context, $entry));

        return ApiResponse::success(null, __('finance.entry_deleted'));
    }

    public function storeFile(Request $request, string $entry): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $request->validate(['file' => ['required', new DocumentFile]]);
        $file = $this->entries->addFile($context, $this->access->findEntry($context, $entry), $request->file('file'));

        return ApiResponse::success($this->payloads->file($file), __('finance.file_added'), 201);
    }

    public function destroyFile(Request $request, string $entry, string $file): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $this->entries->removeFile($context, $this->access->findEntry($context, $entry), $file);

        return ApiResponse::success(null, __('finance.file_removed'));
    }

    public function file(Request $request, string $entry, string $file): StreamedResponse
    {
        $context = $this->access->viewer($request->user());

        return $this->entries->fileResponse($this->access->findEntry($context, $entry), $file, $request->boolean('inline'));
    }

    public function categories(Request $request): JsonResponse
    {
        $context = $this->access->viewer($request->user());

        return ApiResponse::success([
            'built_in' => [
                'income' => array_values(array_diff(FinanceCategory::valuesFor(FinanceDirection::Income), ['custom'])),
                'expense' => array_values(array_diff(FinanceCategory::valuesFor(FinanceDirection::Expense), ['custom'])),
            ],
            'custom' => $this->entries->categories($context)->map(fn ($category) => $this->payloads->category($category))->all(),
            'methods' => PaymentMethod::values(),
            'can_manage' => $context->can(ChamberPermission::ManageFinances),
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $data = $request->validate([
            'direction' => ['required', Rule::in(FinanceDirection::values())],
            'name' => ['required', 'string', 'min:2', 'max:80'],
        ]);
        $category = $this->entries->addCategory($context, FinanceDirection::from($data['direction']), $data['name']);

        return ApiResponse::success($this->payloads->category($category), __('finance.category_saved'), 201);
    }

    public function destroyCategory(Request $request, string $category): JsonResponse
    {
        $context = $this->access->manager($request->user());
        $this->entries->removeCategory($context, $category);

        return ApiResponse::success(null, __('finance.category_removed'));
    }

    /** @return array<string, mixed> */
    private function rules(PracticeContext $context, bool $creating): array
    {
        $need = $creating ? 'required' : 'sometimes';

        return [
            'category' => [$creating ? 'required_without:custom_category' : 'sometimes', 'nullable', Rule::in(FinanceCategory::values())],
            'custom_category' => ['sometimes', 'nullable', 'uuid'],
            'entry_date' => [$need, 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.$this->access->today($context)],
            'amount_minor' => [$need, 'integer', 'min:1', 'max:'.(int) config('legalworkspace.finance.max_amount_minor')],
            'description' => [$need, 'string', 'min:2', 'max:300'],
            'party' => ['sometimes', 'nullable', 'string', 'max:160'],
            'method' => ['sometimes', 'nullable', Rule::in(PaymentMethod::values())],
            'reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'case' => ['sometimes', 'nullable', 'uuid'],
            'client' => ['sometimes', 'nullable', 'uuid'],
            'files' => ['sometimes', 'array', 'max:'.(int) config('legalworkspace.finance.entry_max_files', 5)],
            'files.*' => [new DocumentFile],
        ];
    }
}

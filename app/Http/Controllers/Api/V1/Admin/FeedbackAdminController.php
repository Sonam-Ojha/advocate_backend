<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\FeedbackCategory;
use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Enums\SupportPriority;
use App\Http\Controllers\Controller;
use App\Models\FeedbackItem;
use App\Services\Admin\AdminAudit;
use App\Services\Feedback\FeedbackItems;
use App\Services\Feedback\FeedbackPayloads;
use App\Support\Api\ApiResponse;
use App\Support\Api\Paginated;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Feedback and feature requests in the Super Admin console (Phase 16, group C): list / filter / search, detail with history,
 * update (status, priority, category, response, internal note), duplicate linking. Audited without the response or note text.
 */
class FeedbackAdminController extends Controller
{
    public function __construct(
        private readonly FeedbackItems $feedback,
        private readonly FeedbackPayloads $payloads,
        private readonly AdminAudit $audit,
    ) {}

    /** GET /api/v1/admin/feedback — status, type, category, priority, duplicates (only|exclude), search (title, description, email). */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(FeedbackStatus::values())],
            'type' => ['nullable', Rule::in(FeedbackType::values())],
            'category' => ['nullable', Rule::in(FeedbackCategory::values())],
            'priority' => ['nullable', Rule::in(SupportPriority::values())],
            'duplicates' => ['nullable', Rule::in(['only', 'exclude'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $search = trim((string) ($data['search'] ?? ''));
        $page = FeedbackItem::query()->with(['requester', 'duplicateOf'])->withCount('duplicates')
            ->when($data['status'] ?? null, fn (Builder $q, $v) => $q->where('status', $v))
            ->when($data['type'] ?? null, fn (Builder $q, $v) => $q->where('type', $v))
            ->when($data['category'] ?? null, fn (Builder $q, $v) => $q->where('category', $v))
            ->when($data['priority'] ?? null, fn (Builder $q, $v) => $q->where('priority', $v))
            ->when(($data['duplicates'] ?? null) === 'only', fn (Builder $q) => $q->whereNotNull('duplicate_of_id'))
            ->when(($data['duplicates'] ?? null) === 'exclude', fn (Builder $q) => $q->whereNull('duplicate_of_id'))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $w) use ($search) {
                Like::any($w, ['title', 'description'], $search);
                $w->orWhereHas('requester', fn (Builder $u) => Like::any($u, ['email'], $search));
            }))
            ->orderByDesc('id')
            ->paginate(Paginated::perPage($request));

        return ApiResponse::success([
            ...Paginated::make($page, fn (FeedbackItem $f) => $this->payloads->forAdmin($f)),
            'options' => [
                'types' => FeedbackType::values(),
                'categories' => FeedbackCategory::values(),
                'statuses' => FeedbackStatus::values(),
                'priorities' => SupportPriority::values(),
            ],
        ]);
    }

    /** GET /api/v1/admin/feedback/{feedback} — with the event history. */
    public function show(string $feedback): JsonResponse
    {
        return ApiResponse::success($this->detail($this->find($feedback)));
    }

    /** PATCH /api/v1/admin/feedback/{feedback} {status?, priority?, category?, admin_response?, internal_note?} */
    public function update(Request $request, string $feedback): JsonResponse
    {
        $item = $this->find($feedback);
        $config = config('legalworkspace.content.feedback');
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(FeedbackStatus::values())],
            'priority' => ['sometimes', Rule::in(SupportPriority::values())],
            'category' => ['sometimes', Rule::in(FeedbackCategory::values())],
            'admin_response' => ['sometimes', 'nullable', 'string', 'max:'.(int) $config['max_response']],
            'internal_note' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);
        $changes = $this->feedback->update($item, $data, $request->user());
        if ($changes !== []) {
            $this->audit->record('feedback.update', 'feedback', $this->target($item),
                array_map(fn (array $c) => $c['from'], $changes), array_map(fn (array $c) => $c['to'], $changes));
        }

        return ApiResponse::success($this->detail($item), __('feedback.messages.updated'));
    }

    /** POST /api/v1/admin/feedback/{feedback}/duplicate {duplicate_of: uuid|null} */
    public function duplicate(Request $request, string $feedback): JsonResponse
    {
        $item = $this->find($feedback);
        $data = $request->validate(['duplicate_of' => ['present', 'nullable', 'uuid']]);
        $of = $data['duplicate_of'] === null ? null : FeedbackItem::query()->with('duplicateOf')->where('uuid', $data['duplicate_of'])->first();
        if ($data['duplicate_of'] !== null && $of === null) {
            throw ValidationException::withMessages(['duplicate_of' => [__('feedback.errors.duplicate_not_found')]]);
        }
        $before = $item->duplicateOf?->uuid;
        try {
            $this->feedback->markDuplicate($item, $of, $request->user());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['duplicate_of' => [__('feedback.errors.duplicate_self')]]);
        }
        $this->audit->record('feedback.duplicate', 'feedback', $this->target($item), ['duplicate_of' => $before], ['duplicate_of' => $item->duplicateOf?->uuid]);

        return ApiResponse::success($this->detail($item), __('feedback.messages.updated'));
    }

    /** GET /api/v1/admin/feedback/{feedback}/history */
    public function history(string $feedback): JsonResponse
    {
        $item = $this->find($feedback);

        return ApiResponse::success(['items' => $this->detail($item)['events']]);
    }

    private function find(string $uuid): FeedbackItem
    {
        return FeedbackItem::query()->with(['requester', 'duplicateOf'])->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function detail(FeedbackItem $item): array
    {
        $item->load(['requester', 'duplicateOf', 'events.actor'])->loadCount('duplicates');

        return $this->payloads->forAdmin($item, true);
    }

    /** @return array{type: string, uuid: string} */
    private function target(FeedbackItem $item): array
    {
        return ['type' => 'feedback', 'uuid' => (string) $item->uuid];
    }
}
